<?php

namespace Threespot\Wp\Tests\Helpers;

use Brain\Monkey\Functions;
use Threespot\Wp\Tests\BrainMonkeyTestCase;

use function Threespot\Wp\Helpers\bis_srcset;

class SrcsetDuplicatesTest extends BrainMonkeyTestCase
{
    /** @var array<string, mixed> */
    private array $metadata = [];

    /** @var array<string, int> */
    private array $options = [];

    /** @var list<string> Sizes Better Image Sizes was asked for */
    private array $made = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->metadata = [];
        $this->options = [];
        $this->made = [];

        Functions\when('wp_using_ext_object_cache')->justReturn(false);
        Functions\when('get_post_meta')->justReturn('');
        Functions\when('get_option')->alias(fn ($name, $default = false) => $this->options[$name] ?? $default);
        Functions\when('wp_get_attachment_metadata')->alias(fn () => $this->metadata ?: false);
        Functions\when('bis_get_attachment_image_src')->alias(function ($id, $size) {
            $this->made[] = "{$size[0]}x{$size[1]}";
            return ['src' => "/{$size[0]}.jpg", 'width' => $size[0], 'height' => $size[1]];
        });
    }

    private function original(int $width, int $height): void
    {
        $this->metadata = ['file' => 'a.jpg', 'width' => $width, 'height' => $height];
    }

    public function test_cropped_sizes_larger_than_the_original_share_one_file(): void
    {
        $this->original(200, 200);

        $this->assertSame(
            '/120.jpg 120w,/220.jpg 220w,/220.jpg 410w,/220.jpg 750w',
            bis_srcset(7, [[120, 120, 1], [220, 220, 1], [410, 410, 1], [750, 750, 1]])
        );
        $this->assertSame(['120x120', '220x220'], $this->made);
    }

    public function test_a_crop_taller_than_the_original_counts_as_larger(): void
    {
        $this->original(1000, 500);

        $this->assertSame('/410.jpg 410w,/750.jpg 750w,/750.jpg 900w', bis_srcset(7, [[410, 410, 1], [750, 750, 1], [900, 900, 1]]));
    }

    public function test_an_uncropped_size_is_larger_only_when_the_original_fits_inside(): void
    {
        $this->original(400, 900);

        // Height 0 means any height
        $this->assertSame('/160.jpg 160w,/320.jpg 320w,/512.jpg 512w,/512.jpg 800w', bis_srcset(7, [[160, 0, 0], [320, 0, 0], [512, 0, 0], [800, 0, 0]]));
        // 600x600 still shrinks a 900px tall image
        $this->assertSame('/600.jpg 600w,/900.jpg 900w,/900.jpg 1200w', bis_srcset(7, [[600, 600, 0], [900, 900, 0], [1200, 1200, 0]]));
    }

    public function test_a_size_equal_to_the_original_is_a_copy(): void
    {
        $this->original(750, 750);

        $this->assertSame('/410.jpg 410w,/750.jpg 750w,/750.jpg 1080w', bis_srcset(7, [[410, 410, 1], [750, 750, 1], [1080, 1080, 1]]));
    }

    public function test_every_size_has_its_own_file_when_the_original_is_larger(): void
    {
        $this->original(3000, 3000);

        $this->assertSame('/120.jpg 120w,/750.jpg 750w', bis_srcset(7, [[120, 120, 1], [750, 750, 1]]));
    }

    public function test_every_size_has_its_own_file_when_the_original_size_is_unknown(): void
    {
        $this->assertSame('/120.jpg 120w,/750.jpg 750w', bis_srcset(7, [[120, 120, 1], [750, 750, 1]]));
    }

    public function test_cropped_sizes_have_their_own_files_when_the_plugin_may_enlarge_images(): void
    {
        $this->original(200, 200);
        $this->options['bis_disabled_upscaling'] = 0;

        $this->assertSame('/220.jpg 220w,/750.jpg 750w', bis_srcset(7, [[220, 220, 1], [750, 750, 1]]));
    }
}
