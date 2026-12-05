<?php

use Laravel\Fortify\Features;

/*
 * Kasir Latansa signs in by username (docs/02 §1). Registration, password
 * reset, e-mail verification and passkeys are removed (COMMON-STANDARD §4);
 * FT-CONTRACT-01 asserts their routes do not exist.
 */
return [
    'guard' => 'web',
    'passwords' => 'users',
    'username' => 'username',
    'email' => 'username',
    'lowercase_usernames' => true,
    'home' => '/',
    'prefix' => '',
    'domain' => null,
    'middleware' => ['web'],
    'limiters' => [
        'login' => 'login',
        'two-factor' => 'two-factor',
    ],
    'views' => true,
    'features' => [
        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]),
    ],
];
