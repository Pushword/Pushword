<?php

declare(strict_types=1);

namespace Pushword\Version;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\OptimisticLockException;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Provider\AdminContextProviderInterface;
use Exception;
use InvalidArgumentException;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\SharedTrait\CustomPropertiesInterface;
use Pushword\Core\Entity\SharedTrait\IdInterface;
use Pushword\Core\Security\ApiTokenCredentials;
use Pushword\Core\Service\RevisionCalculator;
use Pushword\Snippet\Entity\Snippet;
use Pushword\Version\Compare\BlockDiff;
use Pushword\Version\Compare\RevisionComparator;
use Pushword\Version\Entity\VersionLog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Whoever edits a page or a snippet reads its history and goes back to any
 * version of it. Only an admin erases that history.
 *
 * @phpstan-import-type SnapshotMetadata from Versionner
 */
#[AutoconfigureTag('controller.service_arguments')]
#[IsGranted('ROLE_EDITOR')]
class VersionController extends AbstractController
{
    /**
     * Per-type editable fields surfaced in the compare view. The first entry is
     * the body, compared block by block; the rest are small single-line fields.
     *
     * @var array<string, array{editRoute: string, fields: array<string, string>}>
     */
    private const array TYPES = [
        'page' => [
            'editRoute' => 'admin_page_edit',
            'fields' => ['mainContent' => 'versionMainContent', 'h1' => 'H1', 'title' => 'versionTitle', 'slug' => 'Slug'],
        ],
        'snippet' => [
            'editRoute' => 'admin_snippet_edit',
            'fields' => ['content' => 'versionMainContent', 'name' => 'versionTitle', 'slug' => 'Slug'],
        ],
    ];

    private const string PROPERTIES = 'unmanagedPropertiesAsYaml';

    private Versionner $versionner;

    private RevisionComparator $comparator;

    private RevisionCalculator $revisions;

    private TranslatorInterface $translator;

    private AdminContextProviderInterface $adminContextProvider;

    #[Required]
    public function setVersionner(Versionner $versionner): void
    {
        $this->versionner = $versionner;
    }

    #[Required]
    public function setComparator(RevisionComparator $comparator, RevisionCalculator $revisions): void
    {
        $this->comparator = $comparator;
        $this->revisions = $revisions;
    }

    #[Required]
    public function setTranslator(TranslatorInterface $translator): void
    {
        $this->translator = $translator;
    }

    #[Required]
    public function setAdminContextProvider(AdminContextProviderInterface $adminContextProvider): void
    {
        $this->adminContextProvider = $adminContextProvider;
    }

    #[AdminRoute(path: '/version/{type}/{id}/reset', name: 'version_reset', options: ['methods' => ['POST']])]
    #[IsGranted('ROLE_PUSHWORD_ADMIN')]
    public function resetVersioning(Request $request, string $type, int $id): RedirectResponse
    {
        $this->assertCsrfToken($request, 'version_reset_'.$type.'_'.$id);
        $this->versionner->reset($type, $id);
        $this->logActivity($request, $type, $id, null, VersionLog::ACTION_RESET);

        $this->getFlashBagFromRequest($request)->add('success', $this->translator->trans('versionResetHistory'));

        return $this->redirectToEdit($type, $id);
    }

    #[AdminRoute(path: '/version/{type}/{id}/list', name: 'version_list')]
    public function listVersion(string $type, string $id): Response
    {
        $entity = $this->versionner->find($type, $id);

        $versions = $this->versionsOf($type, $id);

        return $this->renderAdmin('@PushwordVersion/list.html.twig', [
            'type' => $type,
            'entity' => $entity,
            'versions' => $versions,
            'editors' => array_map($this->editorIn(...), $versions),
            'current' => $this->currentVersion($type, $entity),
            'effects' => array_map(fn (array $metadata): string => $this->restoreEffect($entity, $metadata), $versions),
            'revision' => $this->revisions->compute($entity),
            'editUrl' => $this->generateUrl(self::TYPES[$type]['editRoute'], ['entityId' => $id]),
        ]);
    }

    #[AdminRoute(path: '/version/{type}/{id}/compare/{versionLeft}/{versionRight}', name: 'version_compare')]
    public function compareVersion(string $type, string $id, string $versionLeft, string $versionRight = 'current'): Response
    {
        $entity = $this->versionner->find($type, $id);
        $before = $this->fieldValues($type, $this->revision($entity, $type, $id, $versionLeft));
        $after = $this->fieldValues($type, $this->revision($entity, $type, $id, $versionRight));
        $versions = $this->versionsOf($type, $id);

        return $this->renderAdmin('@PushwordVersion/compare.html.twig', [
            'type' => $type,
            'entity' => $entity,
            'fields' => $this->fieldLabels($type),
            'before' => $before,
            'after' => $after,
            'versions' => $versions,
            'versionLeft' => $versionLeft,
            'versionRight' => $versionRight,
            'current' => $this->currentVersion($type, $entity),
            'effect' => $this->restoreEffect($entity, $versions[$versionLeft] ?? []),
            'leftEditor' => $this->editorIn($versions[$versionLeft] ?? []),
            'rightEditor' => 'current' === $versionRight
                ? ($entity instanceof Page ? $entity->editedBy?->getUserIdentifier() : null)
                : $this->editorIn($versions[$versionRight] ?? []),
            'revision' => $this->revisions->compute($entity),
            'editUrl' => $this->generateUrl(self::TYPES[$type]['editRoute'], ['entityId' => $id]),
            'changes' => $this->comparator->compare($this->contextPage($entity), $this->fieldLabels($type), $before, $after),
        ]);
    }

    /**
     * Compares a reference version with a copy being edited, after taking one of
     * its blocks back when asked to. Writes nothing: the copy lives in the
     * browser until it is saved.
     */
    #[AdminRoute(path: '/version/{type}/{id}/changes/{version}', name: 'version_changes', options: ['methods' => ['POST']])]
    public function compareWorkingCopy(Request $request, string $type, string $id, string $version): JsonResponse
    {
        $this->assertCsrfToken($request, 'version_save_'.$type.'_'.$id);
        $entity = $this->versionner->find($type, $id);
        $before = $this->fieldValues($type, $this->revision($entity, $type, $id, $version));
        $after = $this->submittedFields($request, $type) + $this->fieldValues($type, $entity);

        if ($request->request->has('restore')) {
            $body = array_key_first(self::TYPES[$type]['fields']);
            $after[$body] = new BlockDiff($before[$body], $after[$body])->restore($request->request->getInt('restore'));
        }

        return new JsonResponse([
            'fields' => $after,
            'html' => $this->renderView('@PushwordVersion/_changes.html.twig', [
                'changes' => $this->comparator->compare($this->contextPage($entity), $this->fieldLabels($type), $before, $after),
                'restorable' => true,
                'first' => false,
            ]),
        ]);
    }

    #[AdminRoute(path: '/version/{type}/{id}/save-compare', name: 'version_save_compare', options: ['methods' => ['POST']])]
    public function saveCompare(Request $request, string $type, int $id): Response
    {
        $this->assertCsrfToken($request, 'version_save_'.$type.'_'.$id);
        $entity = $this->versionner->find($type, $id);

        $revision = $request->request->get('revision');
        if (null !== $revision && $revision !== $this->revisions->compute($entity)) {
            return new Response($this->translator->trans('versionSaveConflict'), Response::HTTP_CONFLICT);
        }

        $accessor = PropertyAccess::createPropertyAccessor();
        $values = $this->submittedFields($request, $type);
        $yaml = $values[self::PROPERTIES] ?? null;
        unset($values[self::PROPERTIES]);

        foreach ($values as $field => $value) {
            $accessor->setValue($entity, $field, $value);
        }

        if ($entity instanceof CustomPropertiesInterface && null !== $yaml) {
            try {
                $entity->setUnmanagedPropertiesFromYaml($yaml, merge: true);
            } catch (ParseException|InvalidArgumentException) {
                $this->getFlashBagFromRequest($request)->add('warning', $this->translator->trans('versionCustomPropertiesInvalid'));
            }
        }

        $this->versionner->flush();

        $this->getFlashBagFromRequest($request)->add('success', $this->translator->trans('versionSaveSuccess'));

        // Following a redirect in the background would use up the flash message.
        return $request->isXmlHttpRequest()
            ? new JsonResponse(['url' => $this->generateUrl(self::TYPES[$type]['editRoute'], ['entityId' => $id])])
            : $this->redirectToEdit($type, $id);
    }

    /** @return non-empty-array<string, string> */
    private function fieldLabels(string $type): array
    {
        return [...self::TYPES[$type]['fields'], self::PROPERTIES => 'versionCustomProperties'];
    }

    private function revision(object $entity, string $type, string $id, string $version): object
    {
        return 'current' === $version
            ? $entity
            : $this->versionner->populate($this->newEntity($type), $type, $id, $version);
    }

    /** @return non-empty-array<string, string> */
    private function fieldValues(string $type, object $entity): array
    {
        $accessor = PropertyAccess::createPropertyAccessor();
        $values = [];
        foreach (array_keys($this->fieldLabels($type)) as $field) {
            $value = $accessor->getValue($entity, $field);
            $values[$field] = \is_scalar($value) ? (string) $value : '';
        }

        return $values;
    }

    /** @return array<string, string> */
    private function submittedFields(Request $request, string $type): array
    {
        return array_filter(
            array_intersect_key($request->request->all(), $this->fieldLabels($type)),
            is_string(...),
        );
    }

    /** A snippet has no page of its own: it renders on a blank one of its site. */
    private function contextPage(object $entity): Page
    {
        if ($entity instanceof Page) {
            return $entity;
        }

        $page = new Page(false);
        if ($entity instanceof Snippet) {
            $page->host = $entity->host;
            $page->slug = $entity->slug;
        }

        return $page;
    }

    /** @return array<string, SnapshotMetadata> */
    private function versionsOf(string $type, string $id): array
    {
        $versions = [];
        foreach ($this->versionner->getVersions($type, $id) as $version) {
            $versions[$version] = $this->versionner->metadataOf($type, $id, $version);
        }

        return $versions;
    }

    /** @param SnapshotMetadata $metadata */
    private function editorIn(array $metadata): ?string
    {
        return $metadata['editedBy']['username'] ?? null;
    }

    private function currentVersion(string $type, object $entity): ?string
    {
        \assert($entity instanceof IdInterface);

        return $this->versionner->currentVersion($type, $entity);
    }

    /**
     * What going back to a version does to the page visitors see, as a translation key.
     *
     * @param SnapshotMetadata $metadata
     */
    private function restoreEffect(object $entity, array $metadata): string
    {
        if (! $entity instanceof Page) {
            return 'versionRestoreLive';
        }

        $target = new Page(false);
        $target->publishedAt = $this->dateIn($metadata, 'publishedAt', $entity->publishedAt);
        $target->holdPublicationAt = $this->dateIn($metadata, 'holdPublicationAt', $entity->holdPublicationAt);

        return match (true) {
            ! $target->isPublished() => $entity->isPublished() ? 'versionRestoreUnpublishes' : 'versionRestoreStaysOffline',
            $target->isHoldPublication() => 'versionRestoreHolds',
            default => $entity->isPublished() ? 'versionRestoreLive' : 'versionRestorePublishes',
        };
    }

    /**
     * A snapshot older than the field leaves the page as it is.
     *
     * @param SnapshotMetadata                  $metadata
     * @param 'holdPublicationAt'|'publishedAt' $field
     */
    private function dateIn(array $metadata, string $field, ?DateTimeInterface $current): ?DateTimeInterface
    {
        if (! \array_key_exists($field, $metadata)) {
            return $current;
        }

        return null === $metadata[$field] ? null : new DateTimeImmutable($metadata[$field]);
    }

    /**
     * Open the compare view from the page list or edit form. Fall back to the
     * version list when the entity has no history yet.
     */
    #[AdminRoute(path: '/version/{type}/{id}/review', name: 'version_review')]
    public function reviewVersion(Request $request, string $type, string $id): RedirectResponse
    {
        $versionLeft = $this->versionner->pickComparisonVersion(
            $type,
            $id,
            preferLiveVersion: ! $request->query->getBoolean('previous'),
        );

        if (null === $versionLeft) {
            return $this->redirectToRoute('admin_version_list', ['type' => $type, 'id' => $id]);
        }

        return $this->redirectToRoute('admin_version_compare', [
            'type' => $type,
            'id' => $id,
            'versionLeft' => $versionLeft,
            'versionRight' => 'current',
        ]);
    }

    #[AdminRoute(path: '/version/{type}/{id}/{version}', name: 'version_load', options: ['methods' => ['POST']])]
    public function loadVersion(Request $request, string $type, string $id, string $version): RedirectResponse
    {
        $this->assertCsrfToken($request, 'version_load_'.$type.'_'.$id);
        $entity = $this->versionner->find($type, $id);
        $revision = $request->request->get('revision');
        if (null !== $revision && $revision !== $this->revisions->compute($entity)) {
            return $this->restoreRefused($request, $type, $id, 'versionRestoreConflict');
        }

        try {
            $replaced = $this->versionner->loadVersion($type, $id, $version, $this->getUser()?->getUserIdentifier());
        } catch (OptimisticLockException) {
            return $this->restoreRefused($request, $type, $id, 'versionRestoreConflict');
        } catch (UniqueConstraintViolationException) {
            return $this->restoreRefused($request, $type, $id, 'versionRestoreSlugTaken');
        }

        $this->getFlashBagFromRequest($request)->add('success', $this->renderView('@PushwordVersion/_restored.html.twig', [
            'type' => $type,
            'id' => $id,
            'replaced' => $replaced,
            'revision' => $this->revisions->compute($entity),
        ]));

        return $this->redirectToEdit($type, (int) $id);
    }

    private function restoreRefused(Request $request, string $type, string $id, string $message): RedirectResponse
    {
        $this->getFlashBagFromRequest($request)->add('warning', $this->translator->trans($message));

        return $this->redirectToRoute('admin_version_list', ['type' => $type, 'id' => $id]);
    }

    /** Looks the entity up after the write, so the entry reflects its current content and host. */
    private function logActivity(Request $request, string $type, int|string $id, ?string $version, string $action): void
    {
        $entity = $this->versionner->find($type, $id);
        \assert($entity instanceof IdInterface);
        $this->versionner->logActivity($type, $entity, $version, $action, $this->getUser()?->getUserIdentifier(), ApiTokenCredentials::fromRequest($request));
    }

    private function newEntity(string $type): object
    {
        $class = Versionner::versionableTypes()[$type] ?? throw new Exception('Unknown version type `'.$type.'`');

        return new $class();
    }

    private function redirectToEdit(string $type, int $id): RedirectResponse
    {
        return $this->redirectToRoute(self::TYPES[$type]['editRoute'], ['entityId' => $id]);
    }

    private function getFlashBagFromRequest(Request $request): FlashBagInterface
    {
        $session = $request->getSession();

        if ($session instanceof FlashBagAwareSessionInterface) {
            return $session->getFlashBag();
        }

        throw new Exception();
    }

    private function assertCsrfToken(Request $request, string $tokenId): void
    {
        if (! $this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function renderAdmin(string $view, array $parameters = []): Response
    {
        $parameters['ea'] = $this->adminContextProvider->getContext();

        return $this->render($view, $parameters);
    }
}
