<?php

declare(strict_types=1);

namespace Golpilolz\CsvOm\DependencyInjection;

use Golpilolz\CsvOm\Om\UnitOfWork;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('golpilolz_csv_om');

        $treeBuilder->getRootNode()
            ->children()
                ->scalarNode('directory')
                    ->info('Directory holding the CSV files; entity "file" options are relative to it.')
                    ->defaultValue('%kernel.project_dir%/csv')
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('delimiter')
                    ->info('Default field delimiter, overridable per entity.')
                    ->defaultValue(',')
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => !is_string($v) || strlen($v) !== 1)
                        ->thenInvalid('The delimiter must be a single character, %s given.')
                    ->end()
                ->end()
                ->scalarNode('enclosure')
                    ->info('Default field enclosure, overridable per entity.')
                    ->defaultValue('"')
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => !is_string($v) || strlen($v) !== 1)
                        ->thenInvalid('The enclosure must be a single character, %s given.')
                    ->end()
                ->end()
                ->integerNode('max_cached_cells')
                    ->info('Memory budget of one loaded file, in cells (rows x mapped columns, ~200 bytes each): within it a file is read once and its mapped cells are kept; above it only row offsets are kept and rows are read back on demand. 0 never keeps cells.')
                    ->defaultValue(UnitOfWork::DEFAULT_MAX_CACHED_CELLS)
                    ->min(0)
                ->end()
                ->scalarNode('cache')
                    ->info('Id of a PSR-6 cache pool service (e.g. "cache.app") keeping the scan of each file across requests, keyed by its content: an unchanged file is not parsed again. Only files within max_cached_cells are cached. Null: no cache.')
                    ->defaultNull()
                    ->cannotBeEmpty()
                ->end()
            ->end();

        return $treeBuilder;
    }
}
