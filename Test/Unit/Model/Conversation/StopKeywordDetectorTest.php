<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Conversation;

use Ordo\Automation\Model\Conversation\StopKeywordDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StopKeywordDetectorTest extends TestCase
{
    private StopKeywordDetector $detector;

    protected function setUp(): void
    {
        $this->detector = new StopKeywordDetector();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function keywordProvider(): array
    {
        return [
            'STOP uppercase' => ['STOP'],
            'stop lowercase' => ['stop'],
            'Stop mixed case' => ['Stop'],
            'unsubscribe' => ['unsubscribe'],
            'UNSUBSCRIBE' => ['UNSUBSCRIBE'],
            'cancel' => ['cancel'],
            'CANCEL' => ['CANCEL'],
            'end' => ['end'],
            'END' => ['END'],
            'quit' => ['quit'],
            'QUIT' => ['QUIT'],
            'padded with whitespace' => ['  stop  '],
            'followed by a dot' => ['Stop.'],
            'followed by an exclamation mark' => ['STOP!'],
            'in the quotes copied from the message' => ['“STOP”'],
            'on its own line' => ["\nstop\n"],
        ];
    }

    #[DataProvider('keywordProvider')]
    public function testMatchesEveryStopKeywordCaseInsensitively(string $body): void
    {
        self::assertTrue($this->detector->matches($body));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonKeywordProvider(): array
    {
        return [
            'ordinary reply' => ['Thanks, that helps!'],
            'contains stop as substring but is not the whole message' => ['please stop sending me these'],
            'empty body' => [''],
            'only punctuation' => ['...'],
            'a keyword inside a longer word' => ['nonstop'],
            'a sentence that starts with a keyword' => ['Stop! That is funny'],
            'text that is not valid UTF-8' => ["\xff"],
            'START, the opposite intent' => ['START'],
        ];
    }

    #[DataProvider('nonKeywordProvider')]
    public function testDoesNotMatchNonKeywordBodies(string $body): void
    {
        self::assertFalse($this->detector->matches($body));
    }
}
