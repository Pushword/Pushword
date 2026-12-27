<?php

declare(strict_types=1);

namespace Pushword\Version\Tests;

use PHPUnit\Framework\Attributes\Group;
use Pushword\Admin\Tests\Frontend\AbstractPantherAdminTest;
use Pushword\Core\Entity\Page;
use Pushword\Version\Versionner;
use Symfony\Component\Panther\Client;

#[Group('panther')]
final class CompareBrowserTest extends AbstractPantherAdminTest
{
    private const string BEFORE = "Intro stays here.\n\nThe old blue door.\n\nGone later.";

    private const string AFTER = "Intro stays here.\n\nThe new blue door.\n\n- Added";

    public function testBothViewsEditOneCopyWrittenOnlyWhenSaved(): void
    {
        $page = $this->pageWithTwoVersions();
        $client = $this->openComparison($page);
        self::assertTrue($this->barIsHidden($client), 'there is nothing to save yet');

        $this->scrollAndClick($client, '#version-block-1 [data-version-restore]');
        $this->waitForSummary($client, '2 changes');
        self::assertFalse($this->barIsHidden($client));

        $this->scrollAndClick($client, '#version-undo');
        $this->waitForSummary($client, '3 changes');
        self::assertTrue($this->pollUntilTrue($client, 'return document.getElementById("version-bar").hidden'));

        $this->scrollAndClick($client, '#version-block-1 [data-version-restore]');
        $this->waitForSummary($client, '2 changes');

        $this->scrollAndClick($client, '[data-version-view="markdown"]');
        self::assertTrue($this->pollUntilTrue($client, 'return Boolean(window.monaco?.editor.getDiffEditors?.()[0]?.getModel())'), 'the Markdown view must load');
        self::assertTrue($this->pollUntilTrue($client, <<<'JS'
            return [...document.querySelectorAll("#diff-container .native-edit-context, #diff-container textarea.inputarea")]
                .map((input) => input.getAttribute("aria-label")).join() === "Before,After"
            JS), 'a screen reader tells the two sides apart');
        $source = $client->executeScript('return window.monaco.editor.getDiffEditors()[0].getModel().modified.getValue()');
        self::assertSame("Intro stays here.\n\nThe old blue door.\n\n- Added", $source, 'the Markdown view starts from what the Blocks view did');
        $client->executeScript('const m = window.monaco.editor.getDiffEditors()[0].getModel().modified; m.setValue(m.getValue().replace("- Added", "- Edited in Markdown"))');

        $this->scrollAndClick($client, '[data-version-view="blocks"]');
        self::assertTrue($this->pollUntilTrue($client, 'return document.getElementById("version-changes").textContent.includes("Edited in Markdown")'));
        self::assertSame(self::AFTER, $this->storedContent($page), 'nothing is written before saving');

        $this->scrollAndClick($client, '#version-save');
        self::assertTrue($this->pollUntilTrue($client, 'return location.pathname.endsWith("/edit")'), 'saving goes back to the page');
        self::assertSame("Intro stays here.\n\nThe old blue door.\n\n- Edited in Markdown", $this->storedContent($page));
    }

    public function testRestoringAsksFirstAndIsUndoneFromItsMessage(): void
    {
        $page = $this->pageWithTwoVersions();
        $client = $this->openComparison($page);
        $client->request('GET', self::getContainer()->get('router')->generate('admin_version_list', ['type' => 'page', 'id' => $page->id]));
        $shown = 'return document.getElementById("restore-version-modal").classList.contains("show") && document.activeElement?.dataset.bsDismiss === "modal"';

        $this->scrollAndClick($client, 'form[data-version-load] button');
        self::assertTrue($this->pollUntilTrue($client, $shown), 'the safe button has the focus');
        self::assertSame(self::AFTER, $this->storedContent($page), 'nothing is restored before confirming');
        $dialog = $client->executeScript('return document.getElementById("restore-version-modal").innerText');
        self::assertIsString($dialog);
        self::assertStringContainsString('This version will be online.', $dialog);
        self::assertStringContainsString('The current version stays in the history.', $dialog);
        self::assertTrue($client->executeScript('return document.getElementById("restore-version-date").textContent === document.querySelector("tr:has(form[data-version-load]) time").textContent'), 'the dialog names the version of its row');

        $this->scrollAndClick($client, '#restore-version-confirm');
        self::assertTrue($this->pollUntilTrue($client, 'return Boolean(document.querySelector("#flash-messages form"))'));
        self::assertSame(self::BEFORE, $this->storedContent($page));

        $undone = $client->executeScript('return document.querySelector("#flash-messages form").action');
        self::assertIsString($undone);
        $this->scrollAndClick($client, '#flash-messages form button');
        self::assertTrue($this->pollUntilTrue($client, 'const undo = document.querySelector("#flash-messages form"); return document.readyState === "complete" && undo !== null && undo.action !== arguments[0]', [$undone]));
        // By its hash: a restoration made in the second the page was created writes a snapshot identical to the first.
        $replacedHash = strrchr($this->latestBut($page, 1), '_');
        self::assertIsString($replacedHash);
        self::assertTrue($client->executeScript('return document.querySelector("#flash-messages form").action.endsWith(arguments[0])', [$replacedHash]));
        self::assertSame(self::AFTER, $this->storedContent($page));
    }

    public function testSavingOverSomeoneElsesChangeIsRefusedOnScreen(): void
    {
        $page = $this->pageWithTwoVersions();
        $client = $this->openComparison($page);
        $this->scrollAndClick($client, '#version-block-1 [data-version-restore]');
        $this->waitForSummary($client, '2 changes');

        // Logging in may have replaced the entity manager that created the page.
        $entityManager = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $stored = $entityManager->getRepository(Page::class)->find($page->id);
        self::assertNotNull($stored);
        $stored->mainContent = 'Saved by a colleague.';
        $entityManager->flush();
        self::assertSame('Saved by a colleague.', $this->storedContent($page));

        $this->scrollAndClick($client, '#version-save');
        self::assertTrue($this->pollUntilTrue($client, 'return document.getElementById("version-bar-status").textContent.includes("nothing was written")'));
        self::assertFalse($client->executeScript('return document.getElementById("version-save").disabled'));
        self::assertSame('Saved by a colleague.', $this->storedContent($page));

        // Leaves no unsaved change behind, which would hold the browser on a prompt.
        $this->scrollAndClick($client, '#version-undo');
        $this->waitForSummary($client, '3 changes');
    }

    private function pageWithTwoVersions(): Page
    {
        $entityManager = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $page = new Page();
        $page->host = 'localhost.dev';
        $page->locale = 'en';
        $page->slug = 'compare-browser-'.bin2hex(random_bytes(5));
        $page->h1 = 'Compared';
        $page->mainContent = 'seed';

        $entityManager->persist($page);
        $entityManager->flush();

        // Page ids start over with each test class, their version files do not.
        self::getContainer()->get(Versionner::class)->reset('page', (int) $page->id);

        $page->mainContent = self::BEFORE;
        $entityManager->flush();

        $page->mainContent = self::AFTER;
        $entityManager->flush();

        return $page;
    }

    private function latestBut(Page $page, int $skipped): string
    {
        $versions = self::getContainer()->get(Versionner::class)->getVersions('page', (int) $page->id);
        rsort($versions);

        return $versions[$skipped];
    }

    private function openComparison(Page $page): Client
    {
        $id = (int) $page->id;
        $versions = self::getContainer()->get(Versionner::class)->getVersions('page', $id);
        sort($versions);

        $client = $this->createPantherClientWithLogin();
        $client->request('GET', self::getContainer()->get('router')->generate('admin_version_compare', [
            'type' => 'page',
            'id' => $id,
            'versionLeft' => $versions[0],
            'versionRight' => 'current',
        ]));
        $client->waitFor('#version-summary', self::timeoutLong());
        $this->waitForSummary($client, '3 changes');

        return $client;
    }

    private function waitForSummary(Client $client, string $summary): void
    {
        $this->pollUntilTrue($client, 'return document.getElementById("version-summary")?.textContent === arguments[0]', [$summary]);
        self::assertSame($summary, $client->executeScript('return document.getElementById("version-summary")?.textContent'));
    }

    private function barIsHidden(Client $client): bool
    {
        return true === $client->executeScript('return document.getElementById("version-bar").hidden');
    }

    private function storedContent(Page $page): string
    {
        $content = self::getContainer()->get('doctrine.orm.default_entity_manager')->getConnection()
            ->fetchOne('SELECT main_content FROM page WHERE id = ?', [$page->id]);
        self::assertIsString($content);

        return $content;
    }
}
