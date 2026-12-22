<?php

declare(strict_types=1);

namespace Pushword\Version\DependencyInjection;

use Pushword\Version\Change\ChangeTracking;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('pushword_version');
        $treeBuilder->getRootNode()
            ->children()
                ->scalarNode('storage_dir')
                    ->defaultValue('%kernel.project_dir%/var/log/version')
                    ->cannotBeEmpty()
                ->end()
                ->booleanNode('changes')
                    ->info('Journal what the team changes in every entity (table change_log).')
                    ->defaultTrue()
                ->end()
                ->integerNode('retention_days')
                    ->info('Age at which pw:version:prune deletes change journal entries.')
                    ->defaultValue(365)
                    ->min(1)
                ->end()
                ->arrayNode('tracking')
                    ->info('Entity class => how much of its changes to keep.')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('class')
                    ->enumPrototype()->values(array_column(ChangeTracking::cases(), 'value'))->end()
                ->end()
                ->scalarNode('media_archive_dir')
                    ->info('Must be on the same filesystem as the media directory: files are moved there.')
                    ->defaultValue('%pw.pushword_version.storage_dir%/media')
                    ->cannotBeEmpty()
                ->end()
                ->integerNode('media_retention_days')
                    ->info('How long pw:version:prune keeps replaced and deleted media files. 0 keeps none.')
                    ->defaultValue(30)
                    ->min(0)
                ->end()
            ->end();

        return $treeBuilder;
    }
}
