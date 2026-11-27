<?php

namespace Threespot\Wp\Tests\Cli;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Threespot\Wp\Cli\SearchwpCommand;

require_once __DIR__ . '/stubs.php';

class SearchwpCommandTest extends TestCase
{
    private const ENGINES = [
        'default' => [
            'label' => 'Default',
            'settings' => ['stemming' => true, 'adminengine' => false],
            'sources' => [
                'post.page' => [
                    'attributes' => ['title' => 300, 'content' => 150],
                    'rules' => [],
                    'options' => [],
                ],
            ],
        ],
    ];

    public function test_encode_is_readable_json_ending_in_a_newline(): void
    {
        $json = SearchwpCommand::encodeEngines(['default' => ['label' => 'Café / Default', 'sources' => []]]);

        $this->assertStringContainsString("\n    \"default\": {", $json);
        $this->assertStringContainsString('Café / Default', $json);
        $this->assertStringEndsWith("}\n", $json);
    }

    public function test_decode_round_trips_encode(): void
    {
        $this->assertSame(self::ENGINES, SearchwpCommand::decodeEngines(SearchwpCommand::encodeEngines(self::ENGINES)));
    }

    public function test_decode_rejects_invalid_json(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not valid JSON');

        SearchwpCommand::decodeEngines('{"default": ');
    }

    public function test_decode_rejects_anything_but_named_engines(): void
    {
        $cases = [
            '[]' => 'no engines',
            '"default"' => 'no engines',
            '[{"sources": {}}]' => 'engine names',
            '{"default": "x"}' => '"default" has no sources',
            '{"default": {"label": "Default"}}' => '"default" has no sources',
        ];

        foreach ($cases as $json => $message) {
            try {
                SearchwpCommand::decodeEngines($json);
                $this->fail("Expected an exception for $json");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage(), $json);
            }
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        \WP_CLI::$messages = [];
        \SearchWP\Settings::$engines = [];
        \SearchWP\Settings::$on_save = null;
    }

    public function test_export_stops_with_a_plain_message_when_json_fails(): void
    {
        // Invalid UTF-8, e.g. a label saved through a broken import
        \SearchWP\Settings::$engines = ['default' => ['label' => "Caf\xE9", 'sources' => []]];

        try {
            (new SearchwpCommand())->exportEngines([], []);
            $this->fail('Expected WP_CLI::error()');
        } catch (WpCliError $e) {
            $this->assertStringContainsString("can't be saved as JSON", $e->getMessage());
            $this->assertStringContainsString('UTF-8', $e->getMessage());
        }
    }

    /**
     * Apply a set of engines from a temporary file.
     *
     * @param array<string, mixed> $engines
     */
    private function apply(array $engines): void
    {
        $file = tempnam(sys_get_temp_dir(), 'engines');
        file_put_contents($file, SearchwpCommand::encodeEngines($engines));

        try {
            (new SearchwpCommand())->applyEngines([$file], []);
        } finally {
            unlink($file);
        }
    }

    /**
     * @return string[]
     */
    private function messages(string $type): array
    {
        return array_column(array_filter(\WP_CLI::$messages, fn ($m) => $m[0] === $type), 1);
    }

    public function test_apply_warns_about_parts_searchwp_left_out(): void
    {
        $engines = self::ENGINES;
        $engines['default']['sources']['post.event'] = ['attributes' => ['title' => 80], 'rules' => [], 'options' => []];
        $engines['default']['sources']['post.page']['attributes']['meta'] = ['subtitle' => 40];
        $engines['supplemental'] = ['label' => 'Supplemental', 'sources' => []];

        // SearchWP drops a post type, a meta key and an engine that don't exist here
        \SearchWP\Settings::$on_save = function (array $config): array {
            unset($config['default']['sources']['post.event'], $config['default']['sources']['post.page']['attributes']['meta'], $config['supplemental']);

            return $config;
        };

        $this->apply($engines);

        $warnings = $this->messages('warning');
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('engine "supplemental"', $warnings[0]);
        $this->assertStringContainsString('source "post.event" in engine "default"', $warnings[0]);
        $this->assertStringContainsString('attribute "meta: subtitle" of source "post.page" in engine "default"', $warnings[0]);
        $this->assertCount(1, $this->messages('success'));
    }

    public function test_apply_does_not_warn_when_everything_is_saved(): void
    {
        $this->apply(self::ENGINES);

        $this->assertSame([], $this->messages('warning'));
        $this->assertSame(self::ENGINES, \SearchWP\Settings::$engines);
    }

    public function test_missing_parts_ignore_empty_weights(): void
    {
        // SearchWP doesn't store an attribute with no weight
        $wanted = ['default' => ['sources' => ['post.page' => ['attributes' => ['title' => 300, 'excerpt' => 0, 'meta' => []]]]]];
        $saved = ['default' => ['sources' => ['post.page' => ['attributes' => ['title' => 300]]]]];

        $this->assertSame([], SearchwpCommand::missingParts($wanted, $saved));
    }

    public function test_decode_rejects_numeric_engine_names(): void
    {
        // SearchWP's import renumbers int keys (array_merge), so "2" would be saved as "0"
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('engine "2" has a numeric name');

        SearchwpCommand::decodeEngines('{"default": {"sources": {}}, "2": {"label": "Two", "sources": {}}}');
    }

    public function test_apply_refuses_a_numeric_engine_name(): void
    {
        try {
            $this->apply(['2' => ['label' => 'Two', 'sources' => []]]);
            $this->fail('Expected WP_CLI::error()');
        } catch (WpCliError $e) {
            $this->assertStringContainsString('engine "2" has a numeric name', $e->getMessage());
        }

        $this->assertSame([], \SearchWP\Settings::$engines);
    }
}
