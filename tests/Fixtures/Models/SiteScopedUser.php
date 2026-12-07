<?php

declare(strict_types=1);

namespace Capell\Insights\Tests\Fixtures\Models;

use Capell\Core\Models\Concerns\HasSitePermissions;
use Capell\Tests\Fixtures\Models\User;
use Override;

/** A user whose roles are granted per site, stored in the shared users table, as a site-scoped admin is. */
final class SiteScopedUser extends User
{
    use HasSitePermissions;

    protected $table = 'users';

    protected string $guard_name = 'web';

    #[Override]
    public function getMorphClass(): string
    {
        return User::class;
    }
}
