<?php

declare(strict_types=1);

namespace Pushword\Conversation\Form;

use Doctrine\Bundle\DoctrineBundle\Registry;
use Exception;
use Pushword\Conversation\Entity\Message;
use Pushword\Conversation\Repository\MessageRepository;
use Pushword\Core\Site\SiteConfig;
use Pushword\Core\Site\SiteRegistry;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormFactory;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\AtLeastOneOf;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment as Twig;

abstract class AbstractConversationForm implements ConversationFormInterface
{
    /**
     * Permit to convert integer step to text string for a better readability.
     *
     * @var array<int, string>
     */
    protected static array $step = [
        1 => 'One',
        2 => 'Two',
        3 => 'Three',
        4 => 'Four',
    ];

    protected string $successMessage = 'conversationSendSuccess';

    protected ?int $currentStep = null;

    protected ?int $messageId = null;

    private ?string $workflowToken = null;

    protected Message $message;

    protected SiteConfig $app;

    public function __construct(
        protected Request $request,
        protected Registry $doctrine,
        protected TokenStorageInterface $security,
        protected FormFactory $formFactory,
        protected Twig $twig,
        protected UrlGeneratorInterface $router,
        protected TranslatorInterface $translator,
        protected SiteRegistry $apps,
        protected MessageRepository $messageRepo,
        protected CacheInterface $cache,
    ) {
        $this->app = $this->apps->get();
    }

    /**
     * Initiate Message Entity (or load data from previous message)
     * and return form builder instance.
     *
     * @return FormBuilderInterface<Message>
     */
    protected function initForm(): FormBuilderInterface
    {
        if (1 === $this->getStep()) {
            $this->message = new Message();
            $this->message->setAuthorIpRaw((string) $this->request->getClientIp());
            $this->message->referring = $this->getReferring();
            $this->message->host = $this->app->getMainHost();
        } else {
            $this->loadWorkflow();
            $this->message = $this->messageRepo->find($this->getId())
                ?? throw new NotFoundHttpException('An error occured during the validation ('.$this->getId().')');
        }

        $form = $this->formFactory->createBuilder(FormType::class, $this->message, ['csrf_protection' => false]); // ['csrf_protection' => false]

        $baseUrl = $this->router->generate('pushword_conversation', [
            'type' => $this->getType(),
            'referring' => $this->getReferring(),
        ], UrlGeneratorInterface::ABSOLUTE_URL);

        $queryParams = http_build_query([
            'host' => $this->app->getMainHost(),
            // Carry the locale the current step renders in, so the next step keeps it.
            'locale' => $this->request->getLocale(),
            'token' => $this->getWorkflowToken(),
            'step' => $this->getStep(),
        ]);

        $form->setAction($baseUrl.'?'.$queryParams);

        return $form;
    }

    /**
     * @return FormBuilderInterface<Message>
     */
    public function getCurrentStep(): FormBuilderInterface
    {
        // `?step=` comes from the URL: a step this form does not have is not found.
        $stepName = self::$step[$this->getStep()] ?? null;
        $currentStepMethod = 'getStep'.$stepName;

        if (null === $stepName || ! method_exists($this, $currentStepMethod)) {
            throw new NotFoundHttpException('Conversation step not found.');
        }

        $currentStep = $this->{$currentStepMethod}(); // @phpstan-ignore-line

        if (! $currentStep instanceof FormBuilderInterface) {
            throw new Exception();
        }

        return $currentStep;
    }

    /**
     * @return FormBuilderInterface<Message>
     */
    abstract protected function getStepOne(): FormBuilderInterface;

    /**
     * Return rendered response (success or error).
     */
    public function validCurrentStep(FormInterface $form): string
    {
        $currentStepMethod = 'valid'.self::$step[$this->getStep()];
        if (method_exists($this, $currentStepMethod)) {
            // @phpstan-ignore-next-line
            return $this->{$currentStepMethod}($form);
        }

        return $this->defaultStepValidator($form);
    }

    /** @param FormInterface<Message|null> $form */
    protected function validStepOne(FormInterface $form): string
    {
        return $this->defaultStepValidator($form);
    }

    /** @param FormInterface<Message|null> $form */
    protected function defaultStepValidator(FormInterface $form): string
    {
        if ($form->isValid()) {
            if (1 === $this->getStep() || $form->has('content')) {
                $this->sanitizeConversation();
            }

            if (1 === $this->getStep()) {
                $cacheKey = 'conversation_dedup_'.md5($this->message->getContent().$this->message->authorEmail);
                $isFirstSubmit = false;
                $this->cache->get($cacheKey, static function (ItemInterface $item) use (&$isFirstSubmit): bool {
                    $item->expiresAfter(600);
                    $isFirstSubmit = true;

                    return true;
                });

                if (! $isFirstSubmit) {
                    return $this->showSuccess();
                }
            }

            $this->getDoctrine()->getManager()->persist($this->message);
            $this->getDoctrine()->getManager()->flush();
            $this->messageId = (int) $this->message->id;

            if (false !== $this->getNextStepFunctionName()) {
                $this->advanceStep();

                return $this->showForm($this->getCurrentStep()->getForm());
            }

            $this->deleteWorkflow();

            return $this->showSuccess();
        }

        // return the form with errors highlighted
        return $this->showForm($form);
    }

    private function getView(string $path): string
    {
        return $this->app->getView('/conversation/'.$path, '@PushwordConversation');
    }

    public function getShowFormTemplate(): string
    {
        $view = $this->getView($this->getType().$this->getReferring().'Step'.$this->getStep().'.html.twig');

        if (! $this->twig->getLoader()->exists($view)) {
            $view = $this->getView($this->getType().'Step'.$this->getStep().'.html.twig');
        }

        if (! $this->twig->getLoader()->exists($view)) {
            return $this->getView('conversation.html.twig');
        }

        return $view;
    }

    public function showForm(FormInterface $form): string
    {
        return $this->twig->render($this->getShowFormTemplate(), [
            'conversation' => $form->createView(),
        ]);
    }

    protected function showSuccess(): string
    {
        $view = $this->app->getView('/conversation/alert.html.twig', '@PushwordConversation');

        return $this->twig->render($view, [
            'message' => $this->translator->trans($this->successMessage),
            'context' => 'success',
        ]);
    }

    protected function getNextStepFunctionName(): string|false
    {
        $getFormMethod = 'getStep'.self::$step[$this->getNextStep()];
        if (! method_exists($this, $getFormMethod)) {
            return false;
        }

        return $getFormMethod;
    }

    protected function getNextStep(): int
    {
        return $this->getStep() + 1;
    }

    protected function sanitizeConversation(): void
    {
        $this->message->setContent(htmlspecialchars($this->message->getContent()));
    }

    protected function getStep(): int
    {
        if (null !== $this->currentStep) {
            return $this->currentStep;
        }

        return $this->currentStep = $this->request->query->getInt('step', 1);
    }

    protected function incrementStep(): void
    {
        $currentStep = $this->getStep();

        $this->currentStep = $currentStep + 1;
    }

    /**
     * Move to the next step and persist the workflow behind the current token.
     *
     * The two belong together: the next POST arrives on `?step=N+1` and initForm()
     * reads the stored state, which loadWorkflow() rejects unless its step matches.
     * A subclass driving its own advance calls this rather than incrementStep(),
     * which alone leaves the workflow one step behind and answers the next request
     * with "Conversation workflow not found".
     */
    protected function advanceStep(): void
    {
        $this->incrementStep();
        $this->storeWorkflow();
    }

    protected function getId(): int
    {
        return $this->messageId ?? 0;
    }

    private function getWorkflowToken(): string
    {
        if (null !== $this->workflowToken) {
            return $this->workflowToken;
        }

        $token = $this->request->query->getString('token');
        if (1 !== preg_match('/^[a-f0-9]{64}$/', $token)) {
            if (1 !== $this->getStep()) {
                throw new NotFoundHttpException('Conversation workflow not found.');
            }

            $token = bin2hex(random_bytes(32));
        }

        return $this->workflowToken = $token;
    }

    private function workflowCacheKey(): string
    {
        return 'conversation_workflow_'.hash('sha256', $this->getWorkflowToken());
    }

    private function storeWorkflow(): void
    {
        $key = $this->workflowCacheKey();
        $this->cache->delete($key);
        $state = [
            'id' => $this->getId(),
            'step' => $this->getStep(),
            'type' => $this->getType(),
            'referring' => $this->getReferring(),
            'host' => $this->app->getMainHost(),
        ];

        $this->cache->get($key, static function (ItemInterface $item) use ($state): array {
            $item->expiresAfter(3600);

            return $state;
        });
    }

    private function loadWorkflow(): void
    {
        $state = $this->readWorkflowState();

        if (
            ! \is_array($state)
            || ($state['step'] ?? null) !== $this->getStep()
            || ($state['type'] ?? null) !== $this->getType()
            || ($state['referring'] ?? null) !== $this->getReferring()
            || ($state['host'] ?? null) !== $this->app->getMainHost()
            || ! \is_int($state['id'] ?? null)
        ) {
            throw new NotFoundHttpException('Conversation workflow not found.');
        }

        $this->messageId = $state['id'];
    }

    private function readWorkflowState(): mixed
    {
        return $this->cache->get($this->workflowCacheKey(), static function (ItemInterface $item): null {
            $item->expiresAfter(1);

            return null;
        });
    }

    /**
     * Drop the workflow. A subclass ending the conversation on its own terms calls
     * this before showSuccess(), so the token cannot be replayed.
     */
    protected function deleteWorkflow(): void
    {
        if (null !== $this->workflowToken) {
            $this->cache->delete($this->workflowCacheKey());
        }
    }

    private function get(string $key): string
    {
        $attributes = $this->request->attributes->all();
        $query = $this->request->query->all();
        if (! isset($attributes[$key]) && ! isset($query[$key])) {
            throw new Exception($key.' not found');
        }

        $getOrPost = ($attributes[$key] ?? $query[$key]);
        assert(is_scalar($getOrPost));

        return (string) $getOrPost;
    }

    protected function getReferring(): string
    {
        return $this->get('referring');
    }

    protected function getType(): string
    {
        return $this->get('type');
    }

    protected function getDoctrine(): Registry
    {
        return $this->doctrine;
    }

    /**
     * @return Constraint[]
     */
    protected function getAuthorNameConstraints(): array
    {
        return [
            new NotBlank(),
            new Length(max: 100, maxMessage: 'conversation.name.long'),
        ];
    }

    /**
     * @return Constraint[]
     */
    protected function getAuthorEmailConstraints(bool $canBeAPhoneNumber = false): array
    {
        if ($canBeAPhoneNumber) {
            return [
                new NotBlank(),
                new AtLeastOneOf([
                    new Email(message: 'conversationEmailInvalid'),
                    new Regex(pattern: "/^ *(?:(?:\+|00)33|0)\s*[1-9](?:[\s.-]*\d{2}){4} *$/", message: 'user.phoneNumber.invalid'),
                ])];
        }

        return [
            new NotBlank(),
            new Email(message: 'conversationEmailInvalid', mode: 'strict'),
        ];
    }
}
