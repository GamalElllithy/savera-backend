<?php

namespace App\Services;

use App\Exceptions\SaveraApiException;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Product reviews with moderation (commerce slice).
 *
 * - Every review is born 'pending'; only admin moderation approves or
 *   rejects it, and the public API returns approved reviews only. There
 *   is no auto-approval and no seeded/fake review anywhere.
 * - verified_purchase is evidence-based, never client-asserted: it is
 *   set only when the supplied order (a) passes the owner/phone check,
 *   (b) actually contains the product, and (c) passed confirmation
 *   (confirmed/preparing/shipped/delivered — not pending, not
 *   cancelled). Failed evidence downgrades to an ordinary unverified
 *   review and the order link is not stored.
 * - One live review per identity per product: a logged-in user, or the
 *   same guest email, cannot stack duplicates (pending or approved).
 *   A rejected review does not block a corrected resubmission.
 */
class ReviewService
{
    /** Order statuses that count as purchase evidence. */
    public const EVIDENCE_ORDER_STATUSES = ['confirmed', 'preparing', 'shipped', 'delivered'];

    /**
     * @param  array{author_name:string,author_email:?string,rating:int,locale:string,title:?string,body:string}  $data
     */
    public function submit(
        Product $product,
        array $data,
        ?User $user = null,
        ?string $orderPublicId = null,
        ?string $orderPhone = null,
    ): ProductReview {
        return DB::transaction(function () use ($product, $data, $user, $orderPublicId, $orderPhone) {
            $duplicate = ProductReview::query()
                ->where('product_id', $product->id)
                ->whereIn('status', ['pending', 'approved'])
                ->where(function ($q) use ($user, $data) {
                    if ($user !== null) {
                        $q->where('user_id', $user->id);
                    } elseif (! empty($data['author_email'])) {
                        $q->where('author_email', $data['author_email']);
                    } else {
                        $q->whereRaw('1 = 0');
                    }
                })
                ->exists();
            if ($duplicate) {
                throw new SaveraApiException(
                    'REVIEW_ALREADY_EXISTS',
                    'إنت كتبت تقييم للمنتج ده قبل كده وهو قيد المراجعة أو منشور.',
                    422
                );
            }

            $evidenceOrder = $this->evidenceOrder($product, $user, $orderPublicId, $orderPhone);
            $locale = $data['locale'] === 'en' ? 'en' : 'ar';

            return ProductReview::query()->create([
                'product_id' => $product->id,
                'user_id' => $user?->id,
                'order_id' => $evidenceOrder?->id,
                'author_name' => trim($data['author_name']),
                'author_email' => $data['author_email'] ?? $user?->email,
                'rating' => $data['rating'],
                'locale' => $locale,
                'title_'.$locale => isset($data['title']) && trim((string) $data['title']) !== ''
                    ? trim((string) $data['title']) : null,
                'body_'.$locale => trim($data['body']),
                'status' => 'pending',
                'verified_purchase' => $evidenceOrder !== null,
            ]);
        });
    }

    /**
     * Admin-only moderation. Repeating the current status is an
     * idempotent no-op; approved <-> rejected flips are allowed so a
     * mistaken decision can be corrected, with history in the audit log.
     */
    public function moderate(ProductReview $review, string $to, User $actor, ?string $note = null): ProductReview
    {
        if (! $actor->isAdmin()) {
            throw new SaveraApiException('FORBIDDEN', 'مراجعة التقييمات متاحة للإدارة بس.', 403);
        }
        if (! in_array($to, ProductReview::STATUSES, true)) {
            throw new SaveraApiException(
                'INVALID_REVIEW_STATUS',
                'حالة التقييم دي مش معروفة.',
                422,
                ['allowed' => ProductReview::STATUSES]
            );
        }

        return DB::transaction(function () use ($review, $to, $actor, $note) {
            $locked = ProductReview::query()->whereKey($review->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === $to) {
                return $locked;
            }

            $from = $locked->status;
            $locked->update([
                'status' => $to,
                'moderated_by' => $actor->id,
                'moderated_at' => now(),
                'moderation_note' => $note,
            ]);

            AuditLogger::log($actor->id, 'review.moderated', $locked,
                ['status' => $from], ['status' => $to]);

            return $locked->fresh();
        });
    }

    /**
     * Approved-only aggregate. Average is null (not 0) when there are no
     * approved reviews — zero would read as a real rating.
     *
     * @return array{count:int,average_rating:?string,rating_counts:array<int,int>}
     */
    public function summary(Product $product): array
    {
        $approved = ProductReview::query()
            ->where('product_id', $product->id)
            ->where('status', 'approved');

        $count = (clone $approved)->count();
        $counts = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        foreach ((clone $approved)->selectRaw('rating, COUNT(*) as total')
            ->groupBy('rating')->pluck('total', 'rating') as $rating => $total) {
            $counts[(int) $rating] = (int) $total;
        }

        $average = null;
        if ($count > 0) {
            $sum = (int) (clone $approved)->sum('rating');
            // Decimal string, HALF_UP to 2 places via Money (no floats).
            $average = Money::normalize(bcdiv((string) $sum, (string) $count, 4));
        }

        return ['count' => $count, 'average_rating' => $average, 'rating_counts' => $counts];
    }

    private function evidenceOrder(
        Product $product,
        ?User $user,
        ?string $orderPublicId,
        ?string $orderPhone,
    ): ?Order {
        if ($orderPublicId === null || trim($orderPublicId) === '') {
            return null;
        }

        $order = Order::query()->where('public_id', $orderPublicId)->first();
        if ($order === null || ! in_array($order->status, self::EVIDENCE_ORDER_STATUSES, true)) {
            return null;
        }

        $owned = $user !== null && $order->user_id === $user->id;
        if (! $owned && ! OrderAccess::phoneMatches($orderPhone, $order)) {
            return null;
        }

        $containsProduct = $order->items()
            ->whereHas('variant', fn ($q) => $q->where('product_id', $product->id))
            ->exists();

        return $containsProduct ? $order : null;
    }
}
