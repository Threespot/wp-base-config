<?php

namespace Threespot\Wp\Tests\Helpers;

use Brain\Monkey\Functions;
use Threespot\Wp\MuPlugins\ImageConfig;
use Threespot\Wp\Tests\BrainMonkeyTestCase;

use function Threespot\Wp\Helpers\bis_image_src;

class ImageLookupCacheTest extends BrainMonkeyTestCase
{
    /** @var array<string, mixed> */
    private array $cache = [];

    private int $lookups = 0;

    private string $baseUrl = 'https://live.example.org/wp-content/uploads';

    protected function setUp(): void
    {
        parent::setUp();

        if (!defined('DAY_IN_SECONDS')) {
            define('DAY_IN_SECONDS', 86400);
        }

        $this->cache = [];
        $this->lookups = 0;

        Functions\when('wp_using_ext_object_cache')->justReturn(true);
        Functions\when('wp_json_encode')->alias('json_encode');
        Functions\when('wp_upload_dir')->alias(fn () => ['baseurl' => $this->baseUrl]);
        Functions\when('wp_cache_get')->alias(fn ($key) => $this->cache[$key] ?? false);
        Functions\when('wp_cache_set')->alias(function ($key, $value) {
            $this->cache[$key] = $value;
            return true;
        });
        Functions\when('wp_cache_delete')->alias(function ($key) {
            unset($this->cache[$key]);
            return true;
        });
        Functions\when('bis_get_attachment_image_src')->alias(function ($id, $size) {
            $this->lookups++;
            return ['src' => "{$this->baseUrl}/bis-images/{$id}/a-{$size[0]}x{$size[1]}.jpg", 'width' => $size[0], 'height' => 90];
        });
    }

    public function test_second_lookup_comes_from_the_cache_and_matches(): void
    {
        $first = bis_image_src(7, [160, 0], false);
        $second = bis_image_src(7, [160, 0], false);

        $this->assertSame(1, $this->lookups);
        $this->assertSame($first, $second);
    }

    public function test_size_and_crop_are_separate_lookups(): void
    {
        bis_image_src(7, [160, 160], false);
        bis_image_src(7, [320, 320], false);
        bis_image_src(7, [160, 160], [0.5, 0.5]);
        bis_image_src(7, [160, 160], [0.2, 0.5]);

        $this->assertSame(4, $this->lookups);
    }

    public function test_url_follows_the_current_domain(): void
    {
        bis_image_src(7, [160, 0], false);
        $this->baseUrl = 'https://www.example.org/wp-content/uploads';

        $this->assertSame(
            'https://www.example.org/wp-content/uploads/bis-images/7/a-160x0.jpg',
            bis_image_src(7, [160, 0], false)['src']
        );
        $this->assertSame(1, $this->lookups);
    }

    public function test_empty_result_is_not_kept(): void
    {
        Functions\when('bis_get_attachment_image_src')->justReturn([]);

        $this->assertSame([], bis_image_src(7, [160, 0], false));
        $this->assertSame([], $this->cache);
    }

    public function test_result_outside_uploads_is_returned_but_not_kept(): void
    {
        Functions\when('bis_get_attachment_image_src')->justReturn(['src' => 'https://cdn.example.com/a.jpg', 'width' => 1, 'height' => 1]);

        $this->assertSame('https://cdn.example.com/a.jpg', bis_image_src(7, [160, 0], false)['src']);
        $this->assertSame([], $this->cache);
    }

    public function test_no_caching_without_a_persistent_object_cache(): void
    {
        Functions\when('wp_using_ext_object_cache')->justReturn(false);

        bis_image_src(7, [160, 0], false);
        bis_image_src(7, [160, 0], false);

        $this->assertSame(2, $this->lookups);
        $this->assertSame([], $this->cache);
    }

    public function test_clearing_one_image_leaves_the_others(): void
    {
        bis_image_src(7, [160, 0], false);
        bis_image_src(8, [160, 0], false);

        $this->assertSame(['width' => 400], ImageConfig::clearUpdatedImage(['width' => 400], 7));

        bis_image_src(7, [160, 0], false);
        bis_image_src(8, [160, 0], false);
        $this->assertSame(3, $this->lookups);
    }

    public function test_clear_all_forgets_every_image(): void
    {
        bis_image_src(7, [160, 0], false);
        ImageConfig::clearAll();
        bis_image_src(7, [160, 0], false);

        $this->assertSame(2, $this->lookups);
    }
}
