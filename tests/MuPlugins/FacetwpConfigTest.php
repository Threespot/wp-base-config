<?php

namespace Threespot\Wp\Tests\MuPlugins;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Threespot\Wp\MuPlugins\FacetwpConfig;
use Threespot\Wp\Tests\BrainMonkeyTestCase;

/**
 * Behavior tests for FacetwpConfig::pageUrl(), with FWP() stubbed.
 */
class FacetwpConfigTest extends BrainMonkeyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('home_url')->alias(fn (string $path = '') => 'https://example.test' . $path);
        Functions\when('wp_parse_url')->alias(fn (string $url, int $component = -1) => parse_url($url, $component));
        Functions\when('wp_unslash')->alias(fn ($value) => is_string($value) ? stripslashes($value) : $value);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REQUEST_URI']);
        parent::tearDown();
    }

    /**
     * A stand-in for FWP(): its facets, http_params, refresh flag and prefix.
     *
     * @param array<string, mixed> $http_params
     * @param array<string, array<string, mixed>> $facets
     */
    private function stubFwp(array $http_params, array $facets = [], bool $is_refresh = false, string $prefix = '_', string $template = 'wp'): void
    {
        $fwp = (object) [
            'facet' => (object) [
                'facets' => $facets,
                'http_params' => $http_params,
                'template' => ['name' => $template],
            ],
            'request' => (object) ['is_refresh' => $is_refresh],
            'helper' => new class ($prefix) {
                public function __construct(private string $prefix)
                {
                }

                public function get_setting(string $name, $default = '')
                {
                    return $name === 'prefix' ? $this->prefix : $default;
                }
            },
        ];

        Functions\when('FWP')->justReturn($fwp);
    }

    public function test_page_url_uses_facetwps_prefix(): void
    {
        $this->stubFwp(
            ['uri' => 'search', 'get' => ['s' => 'rent', '_ga' => 'x', 'fwp_topic' => 'stale', 'fwp_paged' => '3']],
            ['topic' => ['type' => 'dropdown', 'selected_values' => ['housing']], 'pager' => ['type' => 'pager']],
            false,
            'fwp_'
        );

        $this->assertSame(
            'https://example.test/search/?s=rent&_ga=x&fwp_topic=housing&fwp_paged=2',
            FacetwpConfig::pageUrl(2)
        );
    }

    public function test_page_url_reads_a_refresh_from_the_page_url_it_was_posted_to(): void
    {
        // A refresh that runs before front.js setHash() (popstate, bfcache)
        // posts the page load's $_GET after htmlspecialchars()
        $this->stubFwp(
            ['uri' => 'search', 'get' => ['s' => 'c++ &amp; more', 'n' => 'O&#039;Brien', '_paged' => '2']],
            [],
            true
        );
        $_SERVER['REQUEST_URI'] = '/search/?s=c%2B%2B+%26+more&n=O%27Brien&_paged=2';

        $this->assertSame(
            'https://example.test/search/?s=c%2B%2B%20%26%20more&n=O%27Brien&_paged=3',
            FacetwpConfig::pageUrl(3)
        );
    }

    public function test_page_url_decodes_a_template_refresh_posted_to_the_rest_api(): void
    {
        // A FacetWP listing template refreshes through /wp-json/, which has no
        // page query string, so the posted args are all there is
        $this->stubFwp(['uri' => 'search', 'get' => ['s' => 'arts%20%26%20culture']], [], true, '_', 'resources');
        $_SERVER['REQUEST_URI'] = '/wp-json/facetwp/v1/refresh';

        $this->assertSame('https://example.test/search/?s=arts%20%26%20culture&_paged=2', FacetwpConfig::pageUrl(2));
    }

    public function test_disable_a11y_script_turns_the_setting_off_on_the_front_end(): void
    {
        Functions\when('is_admin')->justReturn(false);
        Functions\when('wp_json_encode')->alias('json_encode');
        Filters\expectApplied('threespot/facetwp/disable_a11y_script')->andReturn(true);

        $stored = json_encode(['settings' => ['load_a11y' => 'yes', 'prefix' => '_']]);

        $this->assertSame(
            ['settings' => ['load_a11y' => 'no', 'prefix' => '_']],
            json_decode(FacetwpConfig::disableA11yScript($stored), true)
        );
    }

    public function test_disable_a11y_script_leaves_the_stored_setting_in_the_admin(): void
    {
        // FacetWP's settings page saves back the whole option it loaded, so an
        // override here would store "no" for good
        Functions\when('is_admin')->justReturn(true);
        Filters\expectApplied('threespot/facetwp/disable_a11y_script')->andReturn(true);

        $stored = json_encode(['settings' => ['load_a11y' => 'yes']]);

        $this->assertSame($stored, FacetwpConfig::disableA11yScript($stored));
    }

    public function test_hide_a11y_toggle_removes_the_field_when_the_switch_is_on(): void
    {
        Filters\expectApplied('threespot/facetwp/disable_a11y_script')->andReturn(true);
        $fields = ['load_jquery' => ['label' => 'Load jQuery'], 'load_a11y' => ['label' => 'Load a11y support']];

        $this->assertSame(
            ['general' => ['fields' => ['load_jquery' => ['label' => 'Load jQuery']]]],
            FacetwpConfig::hideA11yToggle(['general' => ['fields' => $fields]])
        );
    }

    public function test_hide_a11y_toggle_keeps_the_field_when_the_switch_is_off(): void
    {
        $settings = ['general' => ['fields' => ['load_a11y' => ['label' => 'Load a11y support']]]];

        $this->assertSame($settings, FacetwpConfig::hideA11yToggle($settings));
    }

    public function test_select_labelledby_covers_a_per_page_pager(): void
    {
        Functions\stubEscapeFunctions();
        Filters\expectApplied('threespot/facetwp/select_labelledby')->andReturn(true);
        $facet = ['name' => 'per_page', 'type' => 'pager', 'pager_type' => 'per_page'];

        $this->assertSame(
            '<select aria-labelledby="facet-label-per_page" class="facetwp-per-page-select"><option value="10">10</option></select>',
            FacetwpConfig::addSelectLabelledby('<select class="facetwp-per-page-select"><option value="10">10</option></select>', ['facet' => $facet])
        );
    }

    public function test_select_labelledby_leaves_other_pagers_and_labelled_selects(): void
    {
        Functions\stubEscapeFunctions();
        Filters\expectApplied('threespot/facetwp/select_labelledby')->andReturn(true);

        $numbers = '<a class="facetwp-page" data-page="2">2</a>';
        $this->assertSame($numbers, FacetwpConfig::addSelectLabelledby($numbers, ['facet' => ['name' => 'pager', 'type' => 'pager', 'pager_type' => 'numbers']]));

        // GIH labels its per-page <select> with <label for="facet-per_page">
        $with_id = '<select id="facet-per_page" class="facetwp-per-page-select"></select>';
        $this->assertSame($with_id, FacetwpConfig::addSelectLabelledby($with_id, ['facet' => ['name' => 'per_page', 'type' => 'pager', 'pager_type' => 'per_page']]));
    }
}
