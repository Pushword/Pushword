<?php

declare(strict_types=1);

namespace Pushword\Version\Tests\Compare;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pushword\Version\Compare\QuizOutline;

final class QuizOutlineTest extends TestCase
{
    #[DataProvider('quizzes')]
    public function testOutline(string $markdown, ?string $expected): void
    {
        self::assertSame($expected, QuizOutline::of($markdown));
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function quizzes(): iterable
    {
        yield 'questions and answers' => [
            '{% quiz %}{"title":"Huts","questions":[{"q":"Open?","answers":[{"a":"Yes","correct":true},{"a":"No"}],"explanation":"In <June>"}]}{% endquiz %}',
            '<p>Huts</p><ul><li><p>Open?</p><ul><li><p>☑ Yes</p></li><li><p>No</p></li></ul><p>In &lt;June&gt;</p></li></ul>',
        ];
        yield 'function form' => ["{{ quiz('{\"questions\":[{\"q\":\"L\\'eau\"}]}') }}", '<ul><li><p>L&#039;eau</p></li></ul>'];
        yield 'levels and options are named' => [
            '{% quiz %}{"recordResults":false,"levels":[{"difficulty":"Easy","pass":50}]}{% endquiz %}',
            '<p>recordResults : ✗</p><p>levels</p><ul><li><p>Easy</p><p>pass : 50</p></li></ul>',
        ];
        yield 'points of a personality test' => ['{% quiz %}{"a":"climb","weights":{"peak":2}}{% endquiz %}', '<p>climb</p><p>weights</p><p>peak : 2</p>'];
        yield 'right answer that is only an image' => ['{% quiz %}{"correct":true,"media":"1.jpg"}{% endquiz %}', '<p>media : 1.jpg</p><p>☑ </p>'];
        yield 'broken json' => ['{% quiz %}{"title":{% endquiz %}', null];
        yield 'no quiz' => ['Some text', null];
    }
}
