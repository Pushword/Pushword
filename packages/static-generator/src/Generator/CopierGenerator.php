<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Generator;

use Override;
use Symfony\Component\Finder\Finder;

class CopierGenerator extends AbstractGenerator
{
    /** What a static site cannot use: 28 of the 34 MB of `bundles`, copied for each host. */
    private const array ADMIN_BUNDLES = ['easyadmin', 'pushwordadmin', 'pushwordadminblockeditor'];

    #[Override]
    public function generate(?string $host = null): void
    {
        parent::generate($host);

        $symlink = $this->mustSymlinkAssets();
        $entries = $this->app->getStringList('static_assets');

        $issetFavicon = false;

        foreach ($entries as $entry) {
            if ('favicon.ico' === $entry) {
                $issetFavicon = true;
            }

            $this->copyOrSymlink($entry, $symlink);
        }

        // permits to add a favicons to the root dir without extra config if the favicons is in the assets folder
        // else configure in static_assets
        if ($issetFavicon || $this->filesystem->exists($this->getStaticDir().'/favicon.ico')) {
            return;
        }

        $commonFaviconsSpotList = [
            'assets/favicon.ico',
            'assets/favicons/favicon.ico',
        ];
        foreach ($commonFaviconsSpotList as $faviconSpot) {
            if ($this->filesystem->exists($this->publicDir.'/'.$faviconSpot)) {
                $this->copyOrSymlink($faviconSpot, $symlink, 'favicon.ico');
            }
        }
    }

    private function copyOrSymlink(string $entry, bool $symlink, ?string $to = null): void
    {
        $from = $this->publicDir.'/'.$entry;
        $to = $this->getStaticDir().'/'.($to ?? $entry);

        if (! $this->filesystem->exists($from)) {
            return;
        }

        if ($symlink) {
            $relativePath = $this->filesystem->makePathRelative(\dirname($from), \dirname($to));
            $this->filesystem->symlink($relativePath.basename($from), $to);

            return;
        }

        if (is_file($from)) {
            $this->filesystem->copy($from, $to);

            return;
        }

        if ($this->app->getBoolean('static_assets_clean', false) && (is_link($to) || is_dir($to))) {
            $this->filesystem->remove($to);
        }

        if ('bundles' !== $entry) {
            $this->filesystem->mirror($from, $to);

            return;
        }

        $assets = $this->app->getStringList('static_assets');
        $unused = array_filter(self::ADMIN_BUNDLES, static fn (string $bundle): bool => ! \in_array('bundles/'.$bundle, $assets, true));
        $this->filesystem->remove(array_map(static fn (string $bundle): string => $to.'/'.$bundle, $unused));
        $this->filesystem->mirror($from, $to, Finder::create()->in($from)->ignoreDotFiles(false)->ignoreVCS(false)->exclude($unused));
    }
}
