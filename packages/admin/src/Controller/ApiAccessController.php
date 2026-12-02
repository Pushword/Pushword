<?php

declare(strict_types=1);

namespace Pushword\Admin\Controller;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Provider\AdminContextProviderInterface;
use Pushword\Api\Security\ApiTokenSections;
use Pushword\Core\Entity\ApiAccessToken;
use Pushword\Core\Entity\User;
use Pushword\Core\Security\ApiTokenCredentials;
use Pushword\Core\Security\ApiTokenStore;
use Pushword\Core\Site\SiteRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\GreaterThan;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('ROLE_EDITOR')]
final class ApiAccessController extends AbstractController
{
    private const string ALL_SITES = '@all';

    private const array PERMISSIONS = [
        'adminApiAccessRead' => ApiAccessToken::READ,
        'adminApiAccessDraft' => ApiAccessToken::DRAFT,
        'adminApiAccessPublish' => ApiAccessToken::PUBLISH,
        'adminApiAccessFull' => ApiAccessToken::ADMIN,
    ];

    public function __construct(
        private readonly ApiTokenStore $tokens,
        private readonly EntityManagerInterface $entities,
        private readonly SiteRegistry $sites,
        private readonly ClockInterface $clock,
        private readonly TranslatorInterface $translations,
        private readonly AdminContextProviderInterface $adminContext,
        private readonly ?ApiTokenSections $sections = null,
    ) {
    }

    #[AdminRoute(path: '/api-access', name: 'api_access', options: ['methods' => ['GET', 'POST']])]
    public function access(Request $request, #[CurrentUser] User $user): Response
    {
        if (! $this->sections instanceof ApiTokenSections) {
            throw $this->createNotFoundException();
        }

        $hosts = $this->sites->getHosts();
        $sectionChoices = $this->sections->choices();
        $form = $this->createFormBuilder([
            'host' => 1 === \count($hosts) ? $hosts[0] : null,
            'permissions' => [ApiAccessToken::READ],
            'expiresAt' => $this->clock->now()->modify('+7 days'),
        ])->add('name', TextType::class, [
            'label' => 'adminApiAccessName',
            'constraints' => [new NotBlank(), new Length(max: 100)],
        ])->add('host', ChoiceType::class, [
            'label' => 'adminApiAccessSite',
            'choices' => [$this->translations->trans('adminApiAccessAllSites') => self::ALL_SITES] + array_combine($hosts, $hosts),
            'choice_translation_domain' => false,
            'placeholder' => 'adminApiAccessSelectSite',
            'constraints' => [new NotBlank()],
        ])->add('permissions', ChoiceType::class, [
            'label' => 'adminApiAccessPagePermissions',
            'choices' => self::PERMISSIONS,
            'expanded' => true,
            'multiple' => true,
            'help' => 'adminApiAccessFullHelp',
        ])->add('sections', ChoiceType::class, [
            'label' => 'adminApiAccessSections',
            'choices' => $sectionChoices,
            'expanded' => true,
            'multiple' => true,
            'help' => 'adminApiAccessSectionHelp',
            'attr' => ['class' => 'row row-cols-1 row-cols-md-3'],
        ])->add('expiresAt', DateTimeType::class, [
            'label' => 'adminApiAccessExpiry',
            'widget' => 'single_text',
            'input' => 'datetime_immutable',
            'constraints' => [new NotBlank(), new GreaterThan($this->clock->now())],
        ])->getForm();

        $form->handleRequest($request);

        $secret = null;
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{name: string, host: string, permissions: list<string>, sections: list<string>, expiresAt: DateTimeImmutable} $data */
            $data = $form->getData();
            $host = self::ALL_SITES === $data['host'] ? null : $data['host'];
            $global = [...array_intersect($data['permissions'], [ApiAccessToken::ADMIN]), ...$data['sections']];
            if ([] === $data['permissions'] && [] === $global) {
                $form->get('permissions')->addError(new FormError($this->translations->trans('adminApiAccessChoosePermission')));
            } elseif (([] !== $global) !== (null === $host)) {
                $form->get('host')->addError(new FormError($this->translations->trans('adminApiAccessChooseSite')));
            } else {
                $secret = $this->tokens->issue($user, $data['name'], $host, [] !== $global ? $global : $data['permissions'], $data['expiresAt']);
            }
        }

        return $this->render('@pwAdmin/api_access.html.twig', [
            'ea' => $this->adminContext->getContext(),
            'form' => $form,
            'tokens' => $this->entities->getRepository(ApiAccessToken::class)->findBy(['user' => $user], ['id' => 'DESC']),
            'legacyName' => null === $user->apiToken ? null : ApiTokenCredentials::LEGACY_NAME,
            'permissions' => array_flip(self::PERMISSIONS + $sectionChoices),
            'secret' => $secret,
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[AdminRoute(path: '/api-access/{id}/revoke', name: 'api_access_revoke', options: ['methods' => ['POST'], 'requirements' => ['id' => '\d+']])]
    public function revoke(int $id, Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        if (! $this->isCsrfTokenValid('api-access-revoke-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        if (0 === $id) {
            $user->revokeApiToken();
        } else {
            $token = $this->entities->getRepository(ApiAccessToken::class)->findOneBy(['user' => $user, 'id' => $id]);
            if (! $token instanceof ApiAccessToken) {
                throw $this->createNotFoundException();
            }

            $token->revokedAt ??= $this->clock->now();
        }

        $this->entities->flush();

        return $this->redirectToRoute('admin_api_access', status: Response::HTTP_SEE_OTHER);
    }
}
