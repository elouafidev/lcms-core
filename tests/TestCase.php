<?php

declare(strict_types=1);

namespace Tests;

use Core\Auth\Models\User;
use Core\RBAC\Models\Role;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Create an active account holding the super_admin role (full administration access).
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function createSuperAdmin(array $attributes = []): User
    {
        return $this->createUserWithRole('super_admin', $attributes);
    }

    /**
     * Create an active account holding the given role (created on the fly when missing).
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function createUserWithRole(string $roleSlug, array $attributes = []): User
    {
        /** @var User $user */
        $user = User::factory()->create($attributes);

        /** @var Role $role */
        $role = Role::query()->firstOrCreate(
            ['slug' => $roleSlug],
            ['name' => $roleSlug, 'description' => null, 'is_system' => in_array($roleSlug, ['super_admin', 'admin', 'editor'], true)]
        );

        $user->roles()->syncWithoutDetaching([$role->id]);
        $user->unsetRelation('roles');

        return $user;
    }
}
