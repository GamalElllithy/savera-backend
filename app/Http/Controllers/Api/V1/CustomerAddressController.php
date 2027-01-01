<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SaveraApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CustomerAddressRequest;
use App\Http\Resources\Api\V1\CustomerAddressResource;
use App\Models\CustomerAddress;
use App\Services\CustomerAddressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Customer address book (PHASE 05/07). Session auth + CSRF (web group,
 * RequireAccountAuthentication middleware on the routes: guest = 401
 * JSON for any Accept header). Every query is owner-scoped and
 * someone else's address is the same 404 as a missing one; the Policy is
 * checked as a second gate. Default invariant: CustomerAddressService.
 */
class CustomerAddressController extends Controller
{
    public function __construct(private CustomerAddressService $addresses) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', CustomerAddress::class);

        $addresses = CustomerAddress::query()
            ->where('user_id', $request->user()->id)
            ->orderByDesc('is_default')->orderBy('created_at')->orderBy('id')
            ->get();

        return response()->json([
            'data' => CustomerAddressResource::collection($addresses)->resolve($request),
        ]);
    }

    public function store(CustomerAddressRequest $request): JsonResponse
    {
        Gate::authorize('create', CustomerAddress::class);

        $address = $this->addresses->create($request->user(), $request->validated());

        return response()->json([
            'data' => (new CustomerAddressResource($address))->resolve($request),
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $address = $this->findOwned($request, $id);
        Gate::authorize('view', $address);

        return response()->json([
            'data' => (new CustomerAddressResource($address))->resolve($request),
        ]);
    }

    public function update(CustomerAddressRequest $request, int $id): JsonResponse
    {
        $address = $this->findOwned($request, $id);
        Gate::authorize('update', $address);

        $address = $this->addresses->update($address, $request->validated());

        return response()->json([
            'data' => (new CustomerAddressResource($address))->resolve($request),
        ]);
    }

    public function makeDefault(Request $request, int $id): JsonResponse
    {
        $address = $this->findOwned($request, $id);
        Gate::authorize('update', $address);

        $address = $this->addresses->makeDefault($address);

        return response()->json([
            'data' => (new CustomerAddressResource($address))->resolve($request),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $address = $this->findOwned($request, $id);
        Gate::authorize('delete', $address);

        $this->addresses->delete($address);

        return response()->json(['data' => ['deleted' => true]]);
    }

    private function findOwned(Request $request, int $id): CustomerAddress
    {
        $address = CustomerAddress::query()
            ->where('user_id', $request->user()->id)
            ->whereKey($id)
            ->first();
        if ($address === null) {
            throw new SaveraApiException('NOT_FOUND', 'العنوان ده مش موجود.', 404);
        }

        return $address;
    }
}
