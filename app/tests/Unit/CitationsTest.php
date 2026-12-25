<?php

namespace Tests\Unit;

use App\Assistant\Citations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CitationsTest extends TestCase
{
    public static function answers(): array
    {
        $returns = ['title' => 'Returns', 'url' => '/help/returns'];
        $warranty = ['title' => 'Warranty', 'url' => '/help/warranty'];

        return [
            'no source' => ['Hello.', [['Hello.', []]]],
            'one source' => ['Within 30 days [returns].', [['Within 30 days', [$returns]], ['.', []]]],
            'at the end' => ['Within 30 days. [returns]', [['Within 30 days.', [$returns]]]],
            'two in one' => ['Yes [returns, warranty]!', [['Yes', [$returns, $warranty]], ['!', []]]],
            'two in a row' => ['Yes [returns][warranty]', [['Yes', [$returns]], ['', [$warranty]]]],
            'a Markdown link' => ['Within 30 days [returns](/help/returns).', [['Within 30 days', [$returns]], ['.', []]]],
            'named twice' => ['Yes [returns, returns]', [['Yes', [$returns]]]],
            'invented' => ['Yes [refund-policy]. No [1].', [['Yes', []], ['. No', []], ['.', []]]],
            'not a source' => ['Press [OK] or [Hot water].', [['Press [OK] or [Hot water].', []]]],
            'other scripts' => ['30日以内 [returns]。', [['30日以内', [$returns]], ['。', []]]],
            'only a source' => [' [refund-policy] ', []],
            'nothing' => ["\n", []],
        ];
    }

    #[DataProvider('answers')]
    public function test_sources_are_taken_out_of_the_text(string $text, array $segments): void
    {
        $this->assertSame(
            array_map(fn (array $segment) => array_combine(['text', 'sources'], $segment), $segments),
            Citations::parse($text, ['returns' => 'Returns', 'warranty' => 'Warranty']),
        );
    }

    public function test_the_model_sees_its_sources_again(): void
    {
        $text = 'Within 30 days [returns]. Grinders: 3 years [returns] [warranty].';

        $this->assertSame($text, Citations::toText(Citations::parse($text, ['returns' => 'Returns', 'warranty' => 'Warranty'])));
    }
}
