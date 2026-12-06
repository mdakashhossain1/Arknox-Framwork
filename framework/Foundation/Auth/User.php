<?php

namespace Arknox\Foundation\Auth;

use Arknox\Auth\Authenticatable;
use Arknox\Auth\MustVerifyEmail;
use Arknox\Auth\Passwords\CanResetPassword;
use Arknox\Contracts\Auth\Access\Authorizable as AuthorizableContract;
use Arknox\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Arknox\Contracts\Auth\CanResetPassword as CanResetPasswordContract;
use Arknox\Database\Eloquent\Model;
use Arknox\Foundation\Auth\Access\Authorizable;

class User extends Model implements
    AuthenticatableContract,
    AuthorizableContract,
    CanResetPasswordContract
{
    use Authenticatable, Authorizable, CanResetPassword, MustVerifyEmail;
}
