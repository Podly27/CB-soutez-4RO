<?php

use App\Models\Diary;
use PHPUnit\Framework\Attributes\DataProvider;

class DiaryLinkTest extends TestCase
{
    public static function links(): array
    {
        return [
            [null, null],
            ['An old note instead of a link.', null],
            ['www.example.org', 'https://www.example.org'],
            ['www.example.org/log', 'https://www.example.org/log'],
            ['https://example.org/a?x=1&y=2', 'https://example.org/a?x=1&y=2'],
            ['http://example.org/1', 'http://example.org/1'],
            ['javascript:alert(1)', null],
            ['https://example.org/"', null],
        ];
    }

    #[DataProvider('links')]
    public function testOnlyValidWebLinksAreRendered(?string $value, ?string $expected): void
    {
        $diary = new Diary(['diary_url' => $value]);
        $this->assertSame($expected, $diary->diary_link);
        $this->assertSame($value, $diary->diary_url);
        $this->assertFalse($diary->isDirty('diary_link'));
    }
}
