<?php

namespace App\Services;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Signed-in users come from central_id (read only), plus the developer account kept in configuration.
 */
class CentralUserProvider extends EloquentUserProvider
{
    /**
     * @param  mixed  $identifier
     */
    public function retrieveById($identifier): ?Authenticatable
    {
        if ((string) $identifier === (string) DeveloperAccount::ID) {
            return app(DeveloperAccount::class)->user();
        }

        return parent::retrieveById($identifier);
    }
}
