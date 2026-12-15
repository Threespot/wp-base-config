<?php

namespace Threespot\Wp\Tests\MuPlugins;

use Brain\Monkey\Filters;
use PHPUnit\Framework\Attributes\DataProvider;
use Threespot\Wp\MuPlugins\SearchwpConfig;
use Threespot\Wp\Tests\BrainMonkeyTestCase;

/**
 * Behavior tests for SearchwpConfig. SearchWP passes meta values as an array,
 * even when there's only one.
 */
class SearchwpConfigTest extends BrainMonkeyTestCase
{
    public function test_empties_an_acf_field_key(): void
    {
        $this->assertSame([], SearchwpConfig::skipAcfFieldKeys(['field_event_hotel_name'], ['meta_key' => '_hotel_name']));
        $this->assertSame([], SearchwpConfig::skipAcfFieldKeys('field_65f1c0a2b3d4e', ['meta_key' => '_hotel_name']));
    }

    public function test_empties_repeated_rows_of_field_keys(): void
    {
        $this->assertSame([], SearchwpConfig::skipAcfFieldKeys([['field_a1', 'field_a1']], ['meta_key' => '_hotel_name']));
    }

    /**
     * @param mixed $value
     */
    #[DataProvider('keptValues')]
    public function test_keeps_everything_else($value, string $meta_key): void
    {
        $this->assertSame($value, SearchwpConfig::skipAcfFieldKeys($value, ['meta_key' => $meta_key]));
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function keptValues(): array
    {
        return [
            'field text' => [['The Grand Hotel'], 'hotel_name'],
            'public key that looks like a field key' => [['field_notes'], 'hotel_name'],
            'other private meta' => [['ABC-123'], '_sku'],
            'private text that starts with field_' => [['field_notes from the trip'], '_notes'],
            'field key mixed with text' => [[['field_a1', 'The Grand Hotel']], '_hotel_name'],
            'no value' => [[], '_hotel_name'],
        ];
    }

    public function test_keeps_the_value_without_a_meta_key(): void
    {
        $this->assertSame(['field_a1'], SearchwpConfig::skipAcfFieldKeys(['field_a1']));
    }

    public function test_facetwp_searches_have_no_limit(): void
    {
        $this->assertSame(
            ['s' => 'housing', 'posts_per_page' => -1, 'facetwp' => true],
            SearchwpConfig::removeFacetwpLimit(['s' => 'housing', 'posts_per_page' => 200, 'facetwp' => true])
        );
    }

    public function test_other_searches_keep_their_limit(): void
    {
        $args = ['s' => 'housing', 'posts_per_page' => 10];

        $this->assertSame($args, SearchwpConfig::removeFacetwpLimit($args));
    }

    public function test_filter_keeps_the_facetwp_limit(): void
    {
        Filters\expectApplied('threespot/searchwp/remove_facetwp_limit')->once()->with(true)->andReturn(false);
        $args = ['posts_per_page' => 200, 'facetwp' => true];

        $this->assertSame($args, SearchwpConfig::removeFacetwpLimit($args));
    }

    public function test_filter_turns_it_off(): void
    {
        Filters\expectApplied('threespot/searchwp/skip_acf_field_keys')->once()->with(true)->andReturn(false);

        $this->assertSame(['field_a1'], SearchwpConfig::skipAcfFieldKeys(['field_a1'], ['meta_key' => '_hotel_name']));
    }
}
