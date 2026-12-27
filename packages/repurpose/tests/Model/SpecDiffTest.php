<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Tests\Model;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Pushword\Repurpose\Model\SpecDiff;

final class SpecDiffTest extends TestCase
{
    public function testIdenticalVersionsHaveNothingToTell(): void
    {
        $spec = ['caption' => 'Hello', 'palette' => ['bg' => '#ffffff'], 'slides' => [['title' => 'One']]];

        $diff = new SpecDiff($spec, $spec);

        self::assertSame([], $diff->settings);
        self::assertSame([], $diff->slides);
    }

    public function testAnAddedSlideDoesNotMakeTheNextOnesDiffer(): void
    {
        [$one, $two, $three] = [['title' => 'One'], ['title' => 'Two'], ['title' => 'Three']];

        self::assertSame(
            [['before' => null, 'after' => 1, 'changes' => []]],
            new SpecDiff(['slides' => [$one, $three]], ['slides' => [$one, $two, $three]])->slides,
        );
        self::assertSame(
            [['before' => 1, 'after' => null, 'changes' => []]],
            new SpecDiff(['slides' => [$one, $two, $three]], ['slides' => [$one, $three]])->slides,
        );
    }

    public function testRepeatedSlidesAreMatchedOnlyOnce(): void
    {
        $slide = ['title' => 'Same'];

        self::assertSame(
            [['before' => null, 'after' => 1, 'changes' => []]],
            new SpecDiff(['slides' => [$slide]], ['slides' => [$slide, $slide]])->slides,
        );
    }

    public function testAnEditedSlideTellsEachOfItsFields(): void
    {
        $diff = new SpecDiff(
            ['slides' => [['title' => 'One'], ['title' => 'Two', 'image' => ['media' => 'a.jpg', 'zoom' => 1]]]],
            ['slides' => [['title' => 'One'], ['title' => 'Deux', 'image' => ['media' => 'a.jpg', 'zoom' => 1.5]]]],
        );

        self::assertSame([], $diff->settings);
        self::assertSame([['before' => 1, 'after' => 1, 'changes' => [
            ['path' => ['title'], 'type' => SpecDiff::TEXT, 'before' => 'Two', 'after' => 'Deux'],
            ['path' => ['image', 'zoom'], 'type' => SpecDiff::MEASURE, 'before' => '1', 'after' => '1.5'],
        ]]], $diff->slides);
    }

    public function testASlideLeftAloneBetweenTwoEditsIsPassedOver(): void
    {
        $diff = new SpecDiff(
            ['slides' => [['image' => ['zoom' => 1], 'title' => 'One'], ['title' => 'Two'], ['title' => 'Three']]],
            ['slides' => [['image' => ['zoom' => 2], 'title' => 'Un'], ['title' => 'Two'], ['title' => 'Trois']]],
        );

        self::assertSame([0, 2], array_column($diff->slides, 'after'));
        self::assertSame([['image', 'zoom'], ['title']], array_column($diff->slides[0]['changes'], 'path'));
    }

    public function testAGroupOfFieldsThatAppearsIsToldFieldByField(): void
    {
        $diff = new SpecDiff(['slides' => [['title' => 'One']]], ['slides' => [[
            'title' => 'One',
            'texts' => [['content' => 'Free', 'x' => 0.5]],
        ]]]);

        self::assertSame([
            ['path' => ['texts', 0, 'content'], 'type' => SpecDiff::TEXT, 'before' => null, 'after' => 'Free'],
            ['path' => ['texts', 0, 'x'], 'type' => SpecDiff::MEASURE, 'before' => null, 'after' => '0.5'],
        ], $diff->slides[0]['changes']);
    }

    public function testAGroupThatReplacesASingleValueStaysWhole(): void
    {
        $diff = new SpecDiff(['music' => 'song.mp3'], ['music' => ['media' => 'other.mp3', 'volume' => 0.5]]);

        self::assertSame([['path' => ['music'], 'type' => SpecDiff::TEXT, 'before' => 'song.mp3', 'after' => 'other.mp3, 0.5']], $diff->settings);
    }

    #[TestWith(['caption', 'Before', 'After', SpecDiff::TEXT, 'Before', 'After'])]
    #[TestWith(['caption', null, '', SpecDiff::TEXT, null, ''], 'absent is not empty')]
    #[TestWith(['caption', '0', null, SpecDiff::TEXT, '0', null], 'a zero is a value')]
    #[TestWith(['hashtags', ['alps'], ['alps', 'hike'], SpecDiff::TEXT, 'alps', 'alps, hike'], 'a list of words')]
    #[TestWith(['hashtags', ['alps'], [], SpecDiff::TEXT, 'alps', ''], 'an emptied list')]
    #[TestWith(['accent', '#fff', '#000', SpecDiff::COLOR, '#fff', '#000'])]
    #[TestWith(['status', 'draft', 'posted', SpecDiff::WORD, 'draft', 'posted'])]
    #[TestWith(['swipe', false, true, SpecDiff::WORD, 'no', 'yes'])]
    #[TestWith(['swipe', true, null, SpecDiff::WORD, 'yes', null], 'a field removed keeps its type')]
    #[TestWith(['plannedAt', null, '2027-01-12T09:30', SpecDiff::DATE, null, '2027-01-12T09:30'])]
    #[TestWith(['textScale', 1, 1.2, SpecDiff::MEASURE, '1', '1.2'])]
    #[TestWith(['size', 40, 42, SpecDiff::MEASURE, '40', '42'])]
    #[TestWith(['size', 40, 'large', SpecDiff::TEXT, '40', 'large'], 'the latest value tells the type')]
    public function testAValueIsToldByItsType(string $field, mixed $before, mixed $after, string $type, ?string $told, ?string $toldAfter): void
    {
        self::assertSame(
            [['path' => [$field], 'type' => $type, 'before' => $told, 'after' => $toldAfter]],
            new SpecDiff([$field => $before], [$field => $after])->settings,
        );
    }

    public function testANewLookIsShownOnTheFirstSlide(): void
    {
        [$one, $two] = [['title' => 'One'], ['title' => 'Two']];
        $sample = ['before' => 0, 'after' => 0, 'changes' => []];
        $before = ['palette' => ['bg' => '#ffffff'], 'slides' => [$one, $two]];
        $after = ['palette' => ['bg' => '#000000'], 'slides' => [$one, $two]];

        self::assertSame([$sample], new SpecDiff($before, $after)->slides);
        self::assertSame([], new SpecDiff(['caption' => 'A', 'slides' => [$one]], ['caption' => 'B', 'slides' => [$one]])->slides);

        // Followed by the slides that were edited, and left out when the first one is among them.
        $after['slides'] = [$one, ['title' => 'Deux']];
        self::assertSame([0, 1], array_column(new SpecDiff($before, $after)->slides, 'after'));
        $after['slides'] = [['title' => 'Un'], $two];
        self::assertCount(1, new SpecDiff($before, $after)->slides);

        // A slide added first is not the one it took the place of.
        $after['slides'] = [['title' => 'Zero'], $one, $two];
        self::assertSame([['before' => null, 'after' => 0, 'changes' => []]], new SpecDiff($before, $after)->slides);

        // Nothing to show when a version has no slide.
        self::assertSame([], new SpecDiff(['format' => 'x-1-1', 'slides' => []], ['format' => 'x-16-9', 'slides' => []])->slides);
        self::assertSame([null], array_column(new SpecDiff(['format' => 'x-1-1'], ['format' => 'x-16-9', 'slides' => [$one]])->slides, 'before'));
    }

    public function testAMalformedSlideIsPassedOver(): void
    {
        self::assertSame([], new SpecDiff(['slides' => ['broken']], ['slides' => 'broken'])->slides);
        self::assertSame([], new SpecDiff(['slides' => ['broken', ['title' => 'One']]], ['slides' => [['title' => 'One']]])->slides);
    }
}
