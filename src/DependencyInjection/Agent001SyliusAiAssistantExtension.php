<?php

declare(strict_types=1);

namespace Agent001\SyliusAiAssistantPlugin\DependencyInjection;

use Agent001\SyliusAiAssistantPlugin\Message\CheckSyncSessionMessage;
use Agent001\SyliusAiAssistantPlugin\Message\RefreshCatalogMessage;
use Agent001\SyliusAiAssistantPlugin\Message\SyncCatalogMessage;
use Agent001\SyliusAiAssistantPlugin\Message\SyncProductMessage;
use Sylius\Bundle\CoreBundle\DependencyInjection\PrependDoctrineMigrationsTrait;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\Yaml\Yaml;

final class Agent001SyliusAiAssistantExtension extends Extension implements PrependExtensionInterface
{
    use PrependDoctrineMigrationsTrait;

    public const COMMAND_BUS = 'agent001_sylius_ai_assistant.command_bus';

    public const TRANSPORT = 'agent001_sylius_ai_assistant';

    public const FAILED_TRANSPORT = 'agent001_sylius_ai_assistant_failed';

    private const TRANSPORT_DSN = 'AGENT001_SYLIUS_AI_ASSISTANT_TRANSPORT_DSN';

    private const FAILED_TRANSPORT_DSN = 'AGENT001_SYLIUS_AI_ASSISTANT_FAILED_TRANSPORT_DSN';

    public function load(array $configs, ContainerBuilder $container): void
    {
        $config = $this->processConfiguration($this->getConfiguration($configs, $container), $configs);
        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../../config'));

        $container->setParameter('agent001_sylius_ai_assistant.base_url', $config['base_url']);
        $container->setParameter('agent001_sylius_ai_assistant.api_base_url', $config['api_base_url']);
        $container->setParameter('agent001_sylius_ai_assistant.allowed_origins', $config['allowed_origins']);

        $loader->load('services.yaml');
    }

    public function prepend(ContainerBuilder $container): void
    {
        $this->prependDoctrine($container);
        $this->prependDoctrineMigrations($container);
        $this->prependMessenger($container);
        $this->prependPackages($container);
    }

    /**
     * @param array<mixed> $config
     */
    public function getConfiguration(array $config, ContainerBuilder $container): Configuration
    {
        return new Configuration();
    }

    protected function getMigrationsNamespace(): string
    {
        return 'Agent001\SyliusAiAssistantPlugin\Migrations';
    }

    protected function getMigrationsDirectory(): string
    {
        return '@Agent001SyliusAiAssistantPlugin/src/Migrations';
    }

    /**
     * @return list<string>
     */
    protected function getNamespacesOfMigrationsExecutedBefore(): array
    {
        return [
            'Sylius\\Bundle\\CoreBundle\\Migrations',
        ];
    }

    private function prependDoctrine(ContainerBuilder $container): void
    {
        if (!$container->hasExtension('doctrine')) {
            return;
        }

        $container->prependExtensionConfig('doctrine', [
            'orm' => [
                'mappings' => [
                    'Agent001SyliusAiAssistantPlugin' => [
                        'type' => 'attribute',
                        'dir' => __DIR__ . '/../Entity',
                        'is_bundle' => false,
                        'prefix' => 'Agent001\SyliusAiAssistantPlugin\Entity',
                        'alias' => 'Agent001SyliusAiAssistantPlugin',
                    ],
                ],
            ],
        ]);
    }

    private function prependPackages(ContainerBuilder $container): void
    {
        $directory = __DIR__ . '/../../config';
        foreach ([$directory . '/config.yaml', ...(glob($directory . '/twig_hooks/*.yaml') ?: [])] as $file) {
            $container->addResource(new FileResource($file));
            $packages = Yaml::parseFile($file);
            if (!is_array($packages)) {
                continue;
            }

            foreach ($packages as $extension => $config) {
                if (is_string($extension) && is_array($config) && $container->hasExtension($extension)) {
                    $container->prependExtensionConfig($extension, $config);
                }
            }
        }
    }

    private function prependMessenger(ContainerBuilder $container): void
    {
        $defaults = [
            self::TRANSPORT_DSN => 'doctrine://default?queue_name=' . self::TRANSPORT,
            self::FAILED_TRANSPORT_DSN => 'doctrine://default?queue_name=' . self::FAILED_TRANSPORT,
        ];
        foreach ($defaults as $variable => $dsn) {
            if (!$container->hasParameter(sprintf('env(%s)', $variable))) {
                $container->setParameter(sprintf('env(%s)', $variable), $dsn);
            }
        }

        $container->prependExtensionConfig('framework', [
            'messenger' => [
                'buses' => [
                    self::COMMAND_BUS => [],
                ],
                'transports' => [
                    self::TRANSPORT => [
                        'dsn' => sprintf('%%env(%s)%%', self::TRANSPORT_DSN),
                        'failure_transport' => self::FAILED_TRANSPORT,
                        'retry_strategy' => [
                            'max_retries' => 5,
                            'delay' => 30000,
                            'multiplier' => 2,
                            'max_delay' => 3600000,
                        ],
                    ],
                    self::FAILED_TRANSPORT => [
                        'dsn' => sprintf('%%env(%s)%%', self::FAILED_TRANSPORT_DSN),
                    ],
                ],
                'routing' => [
                    SyncProductMessage::class => self::TRANSPORT,
                    SyncCatalogMessage::class => self::TRANSPORT,
                    RefreshCatalogMessage::class => self::TRANSPORT,
                    CheckSyncSessionMessage::class => self::TRANSPORT,
                ],
            ],
        ]);
    }
}
