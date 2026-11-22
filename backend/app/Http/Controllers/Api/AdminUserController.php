<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminUserController extends Controller
{
    private const ROLES = [
        'requester',
        'inventory_custodian',
        'system_admin',
    ];

    /**
     * List user accounts with optional search, filters, and pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => [
                'sometimes',
                'nullable',
                'string',
                'max:100',
            ],
            'role' => [
                'sometimes',
                'string',
                Rule::in(self::ROLES),
            ],
            'is_active' => [
                'sometimes',
                'boolean',
            ],
            'per_page' => [
                'sometimes',
                'integer',
                'min:1',
                'max:100',
            ],
        ]);

        $query = User::query();

        $search = trim($validated['search'] ?? '');

        if ($search !== '') {
            $pattern = '%' . $search . '%';

            $query->where(function ($builder) use ($pattern): void {
                $builder
                    ->where('name', 'like', $pattern)
                    ->orWhere('email', 'like', $pattern);
            });
        }

        if (array_key_exists('role', $validated)) {
            $query->where('role', $validated['role']);
        }

        if (array_key_exists('is_active', $validated)) {
            $active = filter_var(
                $validated['is_active'],
                FILTER_VALIDATE_BOOLEAN
            );

            $query->where('is_active', $active);
        }

        $users = $query
            ->orderBy('name')
            ->orderBy('id')
            ->paginate((int) ($validated['per_page'] ?? 20));

        return response()->json([
            'data' => $users->getCollection()
                ->map(fn (User $user): array => $this->userPayload($user))
                ->values(),

            'meta' => [
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
            ],
        ]);
    }

    /**
     * Create an account with a server-assigned active status.
     *
     * Passwords are hashed by the User model.
     * Role and account status are assigned by trusted application logic.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
            ],
            'email' => [
                'required',
                'email',
                'max:255',
                'unique:users,email',
            ],
            'password' => [
                'required',
                'string',
                'min:12',
                'confirmed',
            ],
            'role' => [
                'required',
                'string',
                Rule::in(self::ROLES),
            ],
        ]);

        $user = DB::transaction(function () use ($validated): User {
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => $validated['password'],
            ]);

            $user->forceFill([
                'role' => $validated['role'],
                'is_active' => true,
            ])->save();

            return $user->refresh();
        });

        return response()->json([
            'message' => 'User account created successfully.',
            'data' => $this->userPayload($user),
        ], 201);
    }

    /**
     * Update editable account details and role.
     *
     * Account activation is handled by the separate status endpoint.
     */
    public function update(
        Request $request,
        User $user
    ): JsonResponse {
        $validated = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
            ],
            'email' => [
                'sometimes',
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'role' => [
                'sometimes',
                'required',
                'string',
                Rule::in(self::ROLES),
            ],
        ]);

        if ($validated === []) {
            return response()->json([
                'message' => 'At least one editable field must be provided.',
            ], 422);
        }

        $userId = $user->getKey();

        return DB::transaction(function () use (
            $request,
            $validated,
            $userId
        ): JsonResponse {
            $managedUser = User::query()
                ->whereKey($userId)
                ->lockForUpdate()
                ->firstOrFail();

            $changesRole = array_key_exists('role', $validated)
                && $validated['role'] !== $managedUser->role;

            if (
                $changesRole
                && $managedUser->role === 'system_admin'
                && $managedUser->is_active
                && $validated['role'] !== 'system_admin'
            ) {
                $activeAdmins = User::query()
                    ->where('role', 'system_admin')
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->get();

                if ($activeAdmins->count() <= 1) {
                    return response()->json([
                        'message' =>
                            'Cannot remove the last active System Administrator.',
                    ], 409);
                }
            }

            if (
                $changesRole
                && (int) $managedUser->id === (int) $request->user()->id
                && $validated['role'] !== 'system_admin'
            ) {
                return response()->json([
                    'message' =>
                        'You cannot change your own System Administrator role.',
                ], 409);
            }

            // Only profile fields are accepted through ordinary fill().
            $profileFields = array_intersect_key(
                $validated,
                array_flip(['name', 'email'])
            );

            $managedUser->fill($profileFields);

            if (array_key_exists('role', $validated)) {
                $managedUser->forceFill([
                    'role' => $validated['role'],
                ]);
            }

            $managedUser->save();
            $managedUser->refresh();

            return response()->json([
                'message' => 'User account updated successfully.',
                'data' => $this->userPayload($managedUser),
            ]);
        });
    }

    /**
     * Activate or deactivate an account without deleting its history.
     */
    public function updateStatus(
        Request $request,
        User $user
    ): JsonResponse {
        $validated = $request->validate([
            'is_active' => [
                'required',
                'boolean',
            ],
        ]);

        $isActive = filter_var(
            $validated['is_active'],
            FILTER_VALIDATE_BOOLEAN
        );

        $userId = $user->getKey();

        return DB::transaction(function () use (
            $request,
            $userId,
            $isActive
        ): JsonResponse {
            $managedUser = User::query()
                ->whereKey($userId)
                ->lockForUpdate()
                ->firstOrFail();

            // Protect the last active System Administrator.
            if (
                ! $isActive
                && $managedUser->is_active
                && $managedUser->role === 'system_admin'
            ) {
                $activeAdmins = User::query()
                    ->where('role', 'system_admin')
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->get();

                if ($activeAdmins->count() <= 1) {
                    return response()->json([
                        'message' =>
                            'Cannot deactivate the last active System Administrator.',
                    ], 409);
                }
            }

            // An administrator must not lock themselves out.
            if (
                ! $isActive
                && (int) $managedUser->id === (int) $request->user()->id
            ) {
                return response()->json([
                    'message' => 'You cannot deactivate your own account.',
                ], 409);
            }

            $managedUser->is_active = $isActive;
            $managedUser->save();
            $managedUser->refresh();

            return response()->json([
                'message' => $isActive
                    ? 'User account activated successfully.'
                    : 'User account deactivated successfully.',
                'data' => $this->userPayload($managedUser),
            ]);
        });
    }

    /**
     * Return only the account fields safe to expose through the API.
     */
    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'is_active' => $user->is_active,
            'created_at' => $user->created_at?->toISOString(),
            'updated_at' => $user->updated_at?->toISOString(),
        ];
    }
}
