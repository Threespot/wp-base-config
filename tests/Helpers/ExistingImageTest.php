<?php

namespace Threespot\Wp\Tests\Helpers;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Threespot\Wp\Tests\BrainMonkeyTestCase;

use function Threespot\Wp\Helpers\bis_existing_image;
use function Threespot\Wp\Helpers\bis_image_src;

/**
 * Separate processes, because the stand-in plugin class can't be removed again
 * and the other image tests run without it.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class ExistingImageTest extends BrainMonkeyTestCase
{
    private string $dir;

    /** @var array<string, mixed> */
    private array $metadata = ['file' => '2026/12/a.jpg', 'width' => 1000, 'height' => 500];

    private string $mime = 'image/jpeg';

    private int $opened = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/existing-images-' . uniqid();
        mkdir($this->dir . '/7', 0777, true);

        define('BIS_ALLOWED_MIME_TYPES', ['image/jpeg', 'image/png', 'image/webp']);
        define('EXISTING_IMAGES_DIR', $this->dir);
        // The three methods used, as in Better Image Sizes 3.8 to 4.0.1
        eval(<<<'PHP'
            class Better_image_sizes_resizer {
                function get_bis_dir($path = '') { return EXISTING_IMAGES_DIR . '/' . $path; }
                function get_bis_file_name($file, $width, $height, $crop) {
                    $suffix = is_array($crop) ? '-f' . round($crop[0] * 100) . '_' . round($crop[1] * 100) : '';
                    return pathinfo($file, PATHINFO_FILENAME) . "-{$width}x{$height}{$suffix}.jpg";
                }
                function get_bis_path($path) { return str_replace(EXISTING_IMAGES_DIR, 'https://example.org', $path); }
            }
            PHP);

        Functions\when('wp_using_ext_object_cache')->justReturn(false);
        Functions\when('wp_get_attachment_metadata')->alias(fn () => $this->metadata);
        Functions\when('get_post_mime_type')->alias(fn () => $this->mime);
        Functions\when('get_option')->alias(fn ($name, $default = false) => $default);
        // WordPress returns false when the image would not get smaller
        Functions\when('image_resize_dimensions')->alias(
            fn ($ow, $oh, $w, $h) => $w >= $ow ? false : [0, 0, 0, 0, $w, (int) round($oh * $w / $ow), $ow, $oh]
        );
        Functions\when('bis_get_attachment_image_src')->alias(function () {
            $this->opened++;
            return ['src' => 'from the plugin', 'width' => 1, 'height' => 1];
        });
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/7/*') ?: []);
        rmdir($this->dir . '/7');
        rmdir($this->dir);
        parent::tearDown();
    }

    private function made(string $name, string $contents = 'x'): void
    {
        file_put_contents($this->dir . '/7/' . $name, $contents);
    }

    public function test_a_cropped_file_has_the_requested_dimensions(): void
    {
        $this->made('a-240x240-f50_50.jpg');

        $this->assertSame(
            ['src' => 'https://example.org/7/a-240x240-f50_50.jpg', 'width' => 240, 'height' => 240],
            bis_image_src(7, [240, 240], [0.5, 0.5])
        );
        $this->assertSame(0, $this->opened);
    }

    public function test_an_uncropped_file_keeps_the_proportions_of_the_original(): void
    {
        $this->made('a-320x0.jpg');

        $image = bis_existing_image(7, [320, 0], false);
        $this->assertSame([320, 160], [$image['width'], $image['height']]);
    }

    public function test_a_crop_is_ignored_when_a_side_is_zero(): void
    {
        $this->made('a-320x0.jpg');

        $this->assertSame('https://example.org/7/a-320x0.jpg', bis_existing_image(7, [320, 0], [0.5, 0.5])['src']);
    }

    public function test_a_size_larger_than_the_original_has_the_dimensions_of_the_original(): void
    {
        $this->made('a-750x750-f50_50.jpg');
        $this->made('a-1280x0.jpg');

        foreach ([bis_existing_image(7, [750, 750], [0.5, 0.5]), bis_existing_image(7, [1280, 0], false)] as $image) {
            $this->assertSame([1000, 500], [$image['width'], $image['height']]);
        }
    }

    public function test_the_plugin_makes_a_missing_or_empty_file(): void
    {
        $this->made('a-120x120-f50_50.jpg', '');

        $this->assertSame('from the plugin', bis_image_src(7, [120, 120], [0.5, 0.5])['src']);
        $this->assertSame('from the plugin', bis_image_src(7, [240, 240], [0.5, 0.5])['src']);
        $this->assertSame(2, $this->opened);
    }

    public function test_the_plugin_handles_what_this_cannot_work_out(): void
    {
        $this->made('a-240x240-f50_50.jpg');
        $this->made('a-240x240.jpg');

        $this->assertNull(bis_existing_image(7, [240, 240], true), 'A crop by name');

        $this->mime = 'image/gif';
        $this->assertNull(bis_existing_image(7, [240, 240], [0.5, 0.5]), 'A type the plugin does not resize');

        $this->mime = 'image/jpeg';
        $this->metadata = ['file' => '2026/12/a.jpg'];
        $this->assertNull(bis_existing_image(7, [240, 240], [0.5, 0.5]), 'An original of unknown size');
    }
}
