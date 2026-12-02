<?php

namespace App\Services\Actions\Auth;

use App\Models\User;

/**
 * Insert a new user row with the registration payload.
 * 写入 users 表——password 由 User model 的 casts('hashed') 自动 bcrypt。
 *
 * This Action does NOT use BelongsToTenant (users table has no tenant_id).
 * Caller is responsible for ensuring phone uniqueness beforehand.
 * 本 Action 不挂 BelongsToTenant（users 表无 tenant_id）；
 * 调用方需确保手机号唯一后再调用。
 */
final class CreateUserRecordAction
{
    /**
     * Execute the insert.
     *
     * @param  array<string, mixed>  $data  name, phone, password, email
     * @return User the freshly created model instance
     */
    public function execute(array $data): User
    {
        return User::create([
            'name' => $data['name'],
            'phone' => $data['phone'],
            'password' => $data['password'], // auto-bcrypt via casts('hashed')
            'email' => $data['email'] ?? null,
            'status' => User::STATUS_NORMAL,
        ]);
    }
}
