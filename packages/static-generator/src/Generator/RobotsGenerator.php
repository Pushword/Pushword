<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Generator;

use Override;
use Pushword\Core\Controller\PageResolver;
use Pushword\Core\Entity\Page;

class RobotsGenerator extends PageGenerator
{
    #[Override]
    public function generate(?string $host = null): void
    {
        parent::generate($host);

        foreach ($this->app->getLocales() as $locale) {
            foreach (['txt', 'xml'] as $format) {
                $this->generateSitemap($locale, $format);
            }

            $this->generateFeed($locale);
            $this->generateRobotsTxt($locale);
        }

        $this->finishCompression();
    }

    protected function generateSitemap(string $locale, string $format): void
    {
        $liveUri = $this->generateLivePathFor(
            $this->app->getMainHost(),
            'pushword_page_sitemap',
            ['locale' => $locale, '_format' => $format]
        );

        if ($this->app->locale === $locale) {
            $staticFile = $this->getStaticDir().'/sitemap.'.$format;
        } else {
            $staticFile = $this->getStaticDir().'/'.$locale.'/sitemap.'.$format;
        }

        $this->saveAsStatic($liveUri, $staticFile);
    }

    protected function generateFeed(string $locale): void
    {
        $hosts = $this->app->getHostForDoctrineSearch();
        $pages = $this->getPageRepository();
        if (! $pages->getPage('homepage', $hosts) instanceof Page
            && ! $pages->getPage(PageResolver::normalizeSlug($locale), $hosts) instanceof Page) {
            return;
        }

        $liveUri = $this->generateLivePathFor(
            $this->app->getMainHost(),
            'pushword_page_main_feed',
            ['locale' => $locale]
        );

        if ($this->app->get('locale') === $locale) {
            $staticFile = $this->getStaticDir().'/feed.xml';
        } else {
            $staticFile = $this->getStaticDir().'/'.$locale.'/feed.xml';
        }

        $this->saveAsStatic($liveUri, $staticFile);
    }

    protected function generateRobotsTxt(string $locale): void
    {
        $liveUri = $this->generateLivePathFor(
            $this->app->getMainHost(),
            'pushword_page_robots_txt',
            ['locale' => $locale]
        );

        if ($this->app->get('locale') === $locale) {
            $staticFile = $this->getStaticDir().'/robots.txt';
        } else {
            $staticFile = $this->getStaticDir().'/'.$locale.'/robots.txt';
        }

        $this->saveAsStatic($liveUri, $staticFile);
    }
}
