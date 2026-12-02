<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * The developers' sign-in (config auth.developer_account). It is not stored in central_id:
 * the account is built in memory, is never saved, and only works when enabled outside production.
 */
class DeveloperAccount
{
    /**
     * The id the developer account uses in the session. Real central_id ids start at 1.
     */
    public const int ID = 0;

    public function isEnabled(): bool
    {
        $config = config('auth.developer_account');

        return ($config['enabled'] ?? false)
            && ! app()->isProduction()
            && filled($config['email'] ?? null)
            && filled($config['password_hash'] ?? null);
    }

    /**
     * The developer account, when the login and password match it.
     */
    public function attempt(string $login, string $password): ?User
    {
        if (! $this->isEnabled() || $password === '') {
            return null;
        }

        $config = config('auth.developer_account');
        $matchesLogin = in_array(Str::lower(trim($login)), [Str::lower((string) $config['email']), Str::lower((string) $config['username'])], true);

        return $matchesLogin && password_verify($password, (string) $config['password_hash']) ? $this->user() : null;
    }

    /**
     * The developer account as an (unsaved) user, or null when it is not enabled.
     */
    public function user(): ?User
    {
        if (! $this->isEnabled()) {
            return null;
        }

        $config = config('auth.developer_account');

        $user = new User;
        $user->forceFill([
            'id' => self::ID,
            'uuid' => '00000000-0000-0000-0000-000000000000',
            'username' => (string) $config['username'],
            'email' => Str::lower((string) $config['email']),
            'password' => (string) $config['password_hash'],
            'status' => 'active',
            'is_admin' => true,
            'must_change_password' => false,
        ]);
        $user->pendingName = (string) $config['name'];
        $user->exists = true;
        $user->setRelation('employee', null);

        return $user;
    }
}
