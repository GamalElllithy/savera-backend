<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SaveraApiException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Policies\SaveraAdminPolicy;
use App\Services\AccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin account management backend (accounts slice). Admin-only via
 * SaveraAdminPolicy::manageAccounts: guest = 401 (route middleware),
 * customer AND staff = 403 here. Staff manage orders/stock (spec §7);
 * who holds an account and with what role is admin territory.
 *
 * This is the API side only — the admin UI package (savera-admin-v2)
 * keeps its own login/surface and is not duplicated or changed here.
 * No endpoint returns password hashes, remember tokens, or reset
 * tokens; creation is by invitation link (see AccountService).
 */
class AdminAccountController extends Controller
{
    public function __construct(private AccountService $accounts) {}

    public function index(Request $request): JsonResponse
    {
        $this->assertAdmin($request);
        $validated = $request->validate([
            'role' => ['sometimes', 'in:customer,staff,admin'],
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $page = User::query()
            ->when(isset($validated['role']), fn ($q) => $q->where('role', $validated['role']))
            ->when(! empty($validated['q']), function ($q) use ($validated) {
                $term = '%'.str_replace(['%', '_'], ['\%', '\_'], $validated['q']).'%';
                $q->where(fn ($w) => $w->where('name', 'like', $term)
                    ->orWhere('email', 'like', $term));
            })
            ->orderBy('id')
            ->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'data' => collect($page->items())->map(fn (User $u) => AccountService::present($u))->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->assertAdmin($request);
        // Staff/admin only: customers self-register. A client-supplied
        // password is not in the allowlist and is ignored — the
        // invitee sets their own via the reset link.
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'role' => ['required', 'in:staff,admin'],
        ]);

        $result = $this->accounts->createManagedAccount(
            $request->user(), $validated['name'], $validated['email'], $validated['role']);

        return response()->json([
            'data' => AccountService::present($result['user']),
            'reset_link_sent' => $result['reset_link_sent'],
        ], 201);
    }

    public function disable(Request $request, int $id): JsonResponse
    {
        $this->assertAdmin($request);
        $user = $this->accounts->disableAccount($request->user(), $this->find($id));

        return response()->json(['data' => AccountService::present($user)]);
    }

    public function reactivate(Request $request, int $id): JsonResponse
    {
        $this->assertAdmin($request);
        $user = $this->accounts->reactivateAccount($request->user(), $this->find($id));

        return response()->json(['data' => AccountService::present($user)]);
    }

    public function updateRole(Request $request, int $id): JsonResponse
    {
        $this->assertAdmin($request);
        $validated = $request->validate([
            'role' => ['required', 'in:customer,staff,admin'],
        ]);
        $user = $this->accounts->changeRole($request->user(), $this->find($id), $validated['role']);

        return response()->json(['data' => AccountService::present($user)]);
    }

    public function sendPasswordReset(Request $request, int $id): JsonResponse
    {
        $this->assertAdmin($request);
        $target = $this->find($id);
        $sent = $this->accounts->sendPasswordReset($request->user(), $target);

        return response()->json([
            'data' => AccountService::present($target),
            'reset_link_sent' => $sent,
        ]);
    }

    private function find(int $id): User
    {
        $user = User::query()->find($id);
        if ($user === null) {
            throw new SaveraApiException('NOT_FOUND', 'الحساب مش موجود.', 404);
        }

        return $user;
    }

    private function assertAdmin(Request $request): void
    {
        if (! (new SaveraAdminPolicy())->manageAccounts($request->user())) {
            throw new SaveraApiException('FORBIDDEN', 'إدارة الحسابات للإدارة بس.', 403);
        }
    }
}
