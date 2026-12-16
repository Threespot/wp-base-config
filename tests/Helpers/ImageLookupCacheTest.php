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

    private string $file = '2026/12/a.jpg';

    private string $baseDir;

    private string $baseUrl = 'https://live.example.org/wp-content/uploads';

    protected function setUp(): void
    {
        parent::setUp();

        if (!defined('DAY_IN_SECONDS')) {
            define('DAY_IN_SECONDS', 86400);
        }

        if (!defined('MINUTE_IN_SECONDS')) {
            define('MINUTE_IN_SECONDS', 60);
        }

        $this->cache = [];
        $this->lookups = 0;
        $this->baseDir = sys_get_temp_dir() . '/image-lookups-' . uniqid();
        mkdir($this->baseDir);

        Functions\when('wp_using_ext_object_cache')->justReturn(true);
        Functions\when('wp_json_encode')->alias('json_encode');
        Functions\when('wp_upload_dir')->alias(fn () => ['baseurl' => $this->baseUrl, 'basedir' => $this->baseDir]);
        Functions\when('wp_get_attachment_metadata')->alias(fn () => $this->file === '' ? false : ['file' => $this->file]);
        Functions\when('wp_cache_get')->alias(fn ($key) => $this->cache[$key] ?? false);
        Functions\when('wp_cache_set')->alias(function ($key, $value) {
            $this->cache[$key] = $value;
            return true;
        });
        Functions\when('bis_get_attachment_image_src')->alias(function ($id, $size) {
            $this->lookups++;
            $name = "/{$id}-" . pathinfo($this->file, PATHINFO_FILENAME) . "-{$size[0]}x{$size[1]}.jpg";
            touch($this->baseDir . $name);
            return ['src' => $this->baseUrl . $name, 'width' => $size[0], 'height' => 90];
        });
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->baseDir . '/*') ?: []);
        rmdir($this->baseDir);
        parent::tearDown();
    }

    /**
     * @return array<string, mixed> The cached images, without the version
     */
    private function entries(): array
    {
        return array_diff_key($this->cache, ['version' => true]);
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
            'https://www.example.org/wp-content/uploads/7-a-160x0.jpg',
            bis_image_src(7, [160, 0], false)['src']
        );
        $this->assertSame(1, $this->lookups);
    }

    public function test_empty_result_is_not_kept(): void
    {
        Functions\when('bis_get_attachment_image_src')->justReturn([]);

        $this->assertSame([], bis_image_src(7, [160, 0], false));
        $this->assertSame([], $this->entries());
    }

    public function test_result_outside_uploads_is_returned_but_not_kept(): void
    {
        Functions\when('bis_get_attachment_image_src')->justReturn(['src' => 'https://cdn.example.com/a.jpg', 'width' => 1, 'height' => 1]);

        $this->assertSame('https://cdn.example.com/a.jpg', bis_image_src(7, [160, 0], false)['src']);
        $this->assertSame([], $this->entries());
    }

    public function test_no_caching_without_a_persistent_object_cache(): void
    {
        Functions\when('wp_using_ext_object_cache')->justReturn(false);

        bis_image_src(7, [160, 0], false);
        bis_image_src(7, [160, 0], false);

        $this->assertSame(2, $this->lookups);
        $this->assertSame([], $this->entries());
    }

    public function test_file_that_was_not_saved_is_not_kept(): void
    {
        Functions\when('bis_get_attachment_image_src')->justReturn(['src' => $this->baseUrl . '/missing.jpg', 'width' => 1, 'height' => 1]);

        bis_image_src(7, [160, 0], false);
        $this->assertSame([], $this->entries());
    }

    public function test_edited_image_is_looked_up_again(): void
    {
        bis_image_src(7, [160, 0], false);
        $this->file = '2026/12/a-e1234.jpg';

        $this->assertStringEndsWith('/7-a-e1234-160x0.jpg', bis_image_src(7, [160, 0], false)['src']);
    }

    public function test_deleted_image_is_not_served_from_the_cache(): void
    {
        bis_image_src(7, [160, 0], false);
        $this->file = '';
        Functions\when('bis_get_attachment_image_src')->justReturn([]);

        $this->assertSame([], bis_image_src(7, [160, 0], false));
    }

    public function test_a_new_size_does_not_extend_an_old_one(): void
    {
        bis_image_src(7, [160, 0], false);
        $key = array_key_first($this->entries());
        $this->cache[$key]['160x0:false']['expires'] = time() - 1;

        bis_image_src(7, [320, 0], false);
        bis_image_src(7, [160, 0], false);
        $this->assertSame(3, $this->lookups);
    }

    public function test_clear_all_forgets_every_image(): void
    {
        bis_image_src(7, [160, 0], false);
        ImageConfig::clearAll();
        bis_image_src(7, [160, 0], false);

        $this->assertSame(2, $this->lookups);
    }

    public function test_losing_the_version_does_not_bring_old_entries_back(): void
    {
        bis_image_src(7, [160, 0], false);
        unset($this->cache['version']);
        bis_image_src(7, [160, 0], false);

        $this->assertSame(2, $this->lookups);
    }

    public function test_only_a_permitted_deletion_clears_the_cache(): void
    {
        $hooked = 0;
        Functions\when('add_action')->alias(function () use (&$hooked) {
            $hooked++;
        });

        Functions\when('current_user_can')->justReturn(true);
        ImageConfig::clearAfterDeletion();
        $this->assertSame(0, $hooked, 'Viewing the page clears nothing');

        $_GET['delete-bis-image'] = '';
        ImageConfig::clearAfterDeletion();
        $this->assertSame(1, $hooked);

        bis_image_src(7, [160, 0], false);
        bis_image_src(7, [160, 0], false);
        $this->assertSame(2, $this->lookups, 'The cache is off while files are deleted');
        ImageConfig::clearAll();
        bis_image_src(7, [160, 0], false);
        bis_image_src(7, [160, 0], false);
        $this->assertSame(3, $this->lookups, 'and on again afterward');

        Functions\when('current_user_can')->justReturn(false);
        ImageConfig::clearAfterDeletion();
        $this->assertSame(1, $hooked, 'A subscriber clears nothing');
        unset($_GET['delete-bis-image']);
    }
}
