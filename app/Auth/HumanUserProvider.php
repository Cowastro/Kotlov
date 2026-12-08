<?php

namespace App\Auth;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;

final class HumanUserProvider extends EloquentUserProvider
{
    public function retrieveByCredentials(array $credentials)
    {
        $user = parent::retrieveByCredentials($credentials);

        return $user?->service_key ? null : $user;
    }

    public function retrieveById($identifier)
    {
        $user = parent::retrieveById($identifier);

        return $user?->service_key ? null : $user;
    }

    public function retrieveByToken($identifier, $token)
    {
        $user = parent::retrieveByToken($identifier, $token);

        return $user?->service_key ? null : $user;
    }

    public function validateCredentials(Authenticatable $user, array $credentials)
    {
        return ! $user->service_key && parent::validateCredentials($user, $credentials);
    }
}
