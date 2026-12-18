<?php

namespace Threespot\Wp\Tests\MuPlugins;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Threespot\Wp\MuPlugins\AdminConfig;

/**
 * Which REST routes AdminConfig::hideRestUsers() blocks.
 */
class AdminConfigRestUsersTest extends TestCase
{
    /**
     * @return array<string, array{string, bool, int}>
     */
    public static function hiddenRoutes(): array
    {
        return [
            'user list, logged out' => ['/wp/v2/users', false, 0],
            'user list, trailing slash' => ['/wp/v2/users/', false, 0],
            'user list, other casing' => ['/WP/V2/Users', false, 0],
            'one user, logged out' => ['/wp/v2/users/26', false, 0],
            'another user, logged in without edit_posts' => ['/wp/v2/users/26', false, 7],
            'another user whose ID starts with yours' => ['/wp/v2/users/71', false, 7],
            'user list, logged in without edit_posts' => ['/wp/v2/users', false, 7],
            'another user\'s application passwords' => ['/wp/v2/users/26/application-passwords', false, 7],
        ];
    }

    #[DataProvider('hiddenRoutes')]
    public function test_hides(string $route, bool $can_edit_posts, int $user_id): void
    {
        $this->assertTrue(AdminConfig::isRestUsersRouteHidden($route, $can_edit_posts, $user_id));
    }

    /**
     * @return array<string, array{string, bool, int}>
     */
    public static function shownRoutes(): array
    {
        return [
            'user list, editor' => ['/wp/v2/users', true, 3],
            'one user, editor' => ['/wp/v2/users/26', true, 3],
            'your own record by me' => ['/wp/v2/users/me', false, 7],
            'your own record by ID' => ['/wp/v2/users/7', false, 7],
            'your own application passwords' => ['/wp/v2/users/7/application-passwords', false, 7],
            'me, logged out (core answers 401)' => ['/wp/v2/users/me', false, 0],
            'posts' => ['/wp/v2/posts', false, 0],
            'a route that starts with users' => ['/wp/v2/users-directory', false, 0],
            'another namespace' => ['/acme/v1/users', false, 0],
        ];
    }

    #[DataProvider('shownRoutes')]
    public function test_shows(string $route, bool $can_edit_posts, int $user_id): void
    {
        $this->assertFalse(AdminConfig::isRestUsersRouteHidden($route, $can_edit_posts, $user_id));
    }
}
