<?php

declare(strict_types=1);

namespace Pushword\Quiz\Service;

use JsonException;
use Psr\Log\LoggerInterface;
use Pushword\Conversation\Twig\AppExtension;
use Pushword\Core\Entity\Page;
use Pushword\Core\Service\EditorNotice\TwigErrorMarker;
use Pushword\Core\Service\Markdown\BrokenImageComment;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Twig\MediaExtension;
use Pushword\Core\Twig\VideoExtension;
use Pushword\Quiz\Model\Answer;
use Pushword\Quiz\Model\Profile;
use Pushword\Quiz\Model\Question;
use Pushword\Quiz\Model\Quiz;

use function Safe\json_decode;

use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use Twig\Environment as Twig;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Renders a quiz from its JSON payload. Shared by the `{{ quiz('…') }}` Twig
 * function and the `{% quiz %}…{% endquiz %}` tag — registered as a Twig runtime
 * so the tag's compiled node can call it back.
 *
 * Tolerant by design on two axes, both via the shared editor-notice markers: a
 * malformed payload degrades to an invisible TwigErrorMarker (never a 500), and a
 * missing/broken illustration to a BrokenImageComment. Visitors see nothing;
 * EditorNoticeListener turns both into visible badges for ROLE_EDITOR and the page
 * scanner reports them — so the render output stays role-independent (cacheable).
 */
final class QuizRenderer implements RuntimeExtensionInterface
{
    /** Mirrors the fixed 38px box `.pw-quiz-a-img` gets in quiz.css. */
    private const string ANSWER_THUMBNAIL_SIZES = '38px';

    private int $instances = 0;

    public function __construct(
        private readonly SiteRegistry $apps,
        private readonly Twig $twig,
        private readonly QuizFactory $factory,
        private readonly ValidatorInterface $validator,
        private readonly TranslatorInterface $translator,
        private readonly MediaExtension $mediaExtension,
        private readonly VideoExtension $videoExtension,
        private readonly RouterInterface $router,
        private readonly LoggerInterface $logger,
        private readonly QuizResultSigner $resultSigner,
    ) {
    }

    public function render(string $json): string
    {
        try {
            $data = json_decode($json, true);
        } catch (JsonException) {
            return $this->renderError([$this->translator->trans('quiz.error.malformed')]);
        }

        if (! \is_array($data)) {
            return $this->renderError([$this->translator->trans('quiz.error.notAnObject')]);
        }

        /** @var array<string, mixed> $data */
        $quiz = $this->factory->fromArray($data);
        $violations = $this->validator->validate($quiz);

        if (\count($violations) > 0) {
            $messages = [];
            foreach ($violations as $violation) {
                $messages[] = $this->place($violation->getPropertyPath())
                    .$this->translator->trans((string) $violation->getMessage(), [], 'validators');
            }

            return $this->renderError($messages);
        }

        $app = $this->apps->get();
        $template = $app->getView('/component/quiz.html.twig', '@PushwordQuiz');
        $page = $this->apps->getCurrentPage();
        $baseSlug = '';
        if ($page instanceof Page) {
            $baseSlug = $page->slug;
        }

        try {
            return $this->twig->render($template, [
                'quiz' => $quiz,
                'page' => $page,
                'id' => 'pw-quiz-'.(++$this->instances),
                'conversationAvailable' => class_exists(AppExtension::class),
                'resultEndpoint' => $this->resolveResultEndpoint(),
                'resultSignatures' => $this->resultSignatures($quiz, $app->getMainHost(), $baseSlug),
            ]);
        } catch (Throwable $throwable) {
            // Last-resort guard: a broken template must never 500 the page.
            // Per-illustration failures are already swallowed in renderFigure().
            return $this->renderError([$this->translator->trans('quiz.error.rendering', ['%error%' => $throwable->getMessage()])]);
        }
    }

    /**
     * Absolute (live-host) endpoint the runtime posts attempts to, generated here
     * rather than in the template so a failure can be contained: recording results
     * is an optional enhancement, and an unregistered `pushword_quiz_result` route
     * must not blank out the whole quiz (SEO/no-JS Q&A included). On failure it
     * logs a clear warning and returns '' — the runtime then falls back to the
     * relative path, and percentile/share simply stay off.
     */
    private function resolveResultEndpoint(): string
    {
        try {
            return $this->apps->get()->getStr('base_live_url')
                .$this->router->generate('pushword_quiz_result');
        } catch (Throwable $throwable) {
            $this->logger->warning('Quiz result endpoint unavailable, percentile/share disabled: '.$throwable->getMessage());

            return '';
        }
    }

    /** @return array<string, string> */
    private function resultSignatures(Quiz $quiz, string $host, string $baseSlug): array
    {
        $signatures = [$baseSlug => $this->signIfRecorded($quiz, $host, $baseSlug)];
        foreach ($quiz->levels as $index => $level) {
            $slug = $baseSlug.'.'.$index;
            $signatures[$slug] = $this->signIfRecorded($level, $host, $slug);
        }

        return $signatures;
    }

    /**
     * `recordResults: false` is enforced here, not only by the runtime: without a
     * signature, the result endpoint refuses (403) any attempt posted for the quiz.
     */
    private function signIfRecorded(Quiz $quiz, string $host, string $slug): string
    {
        return $quiz->recordResults ? $this->resultSigner->sign($host, $slug) : '';
    }

    /**
     * Question illustration (image, or video using the image as its poster),
     * guarded so a missing/broken media file skips the figure instead of
     * fataling the page an editor is iterating on.
     */
    public function renderFigure(Question $question): string
    {
        try {
            if (null !== $question->video) {
                $media = $this->videoExtension->renderVideo($question->video, $question->media ?? '', $question->alt ?? '');
            } elseif (null !== $question->media) {
                $media = $this->mediaExtension->renderImage(
                    $question->media,
                    alt: $question->alt ?? '',
                    class: 'pw-quiz-media-img',
                    mode: 'responsive',
                    lazy: true,
                    // The quiz declares no width of its own, so it fills the text
                    // column and its illustration is a body image like any other.
                    // `max-height: 50vh` can only make it narrower, never wider.
                    sizes: $this->apps->get()->bodyImageSizes(),
                );
            } else {
                return '';
            }
        } catch (Throwable) {
            return BrokenImageComment::for((string) ($question->media ?? $question->video));
        }

        return '<div class="pw-quiz-media">'.$media.'</div>';
    }

    /**
     * Answer thumbnail, guarded like {@see renderFigure()}.
     */
    public function renderAnswerImage(Answer $answer): string
    {
        if (null === $answer->media) {
            return '';
        }

        try {
            // A 38x38 thumbnail (quiz.css), so it says so: left at the 100vw
            // default it made every answer pull the 1600px candidate.
            return $this->mediaExtension->renderImage($answer->media, alt: $answer->alt ?? '', class: 'pw-quiz-a-img', lazy: true, sizes: self::ANSWER_THUMBNAIL_SIZES);
        } catch (Throwable) {
            return BrokenImageComment::for($answer->media);
        }
    }

    /**
     * Personality-result card illustration, guarded like {@see renderFigure()}.
     */
    public function renderProfileImage(Profile $profile): string
    {
        if (null === $profile->media) {
            return '';
        }

        try {
            return $this->mediaExtension->renderImage(
                $profile->media,
                alt: $profile->alt ?? $profile->title,
                class: 'pw-quiz-profile-img',
                mode: 'responsive',
                lazy: true,
                // `max-width: 100%` of a quiz that fills the text column.
                sizes: $this->apps->get()->bodyImageSizes(),
            );
        } catch (Throwable) {
            return BrokenImageComment::for($profile->media);
        }
    }

    /** `questions[0].answers[1].text` is "Question 1 › Answer 2: " to whoever writes the quiz in the block editor. */
    private function place(string $path): string
    {
        if (0 === preg_match_all('/(\w+)\[(\d+)\]/', $path, $steps, \PREG_SET_ORDER)) {
            return '';
        }

        $words = array_map(fn (array $step): string => $this->translator->trans(
            'quiz.error.place.'.$step[1],
            ['%number%' => (int) $step[2] + 1],
        ), $steps);

        return $this->translator->trans('quiz.error.at', ['%place%' => implode(' › ', $words)]).' ';
    }

    /**
     * An invalid payload degrades to an invisible marker (never a 500, never
     * visible content): EditorNoticeListener turns it into a badge for ROLE_EDITOR
     * and the page scanner reports it.
     *
     * @param string[] $messages
     */
    private function renderError(array $messages): string
    {
        return TwigErrorMarker::for('Quiz: '.implode(' · ', $messages));
    }
}
