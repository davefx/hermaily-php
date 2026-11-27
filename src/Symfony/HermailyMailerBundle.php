<?php

declare(strict_types=1);

namespace Hermaily\Mailer\Symfony;

use Hermaily\Mailer\Transport\HermailyTransportFactory;
use Hermaily\Mailer\Webhook\WebhookParser;
use Hermaily\Mailer\Webhook\WebhookSignatureVerifier;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Registers the hermaily:// mailer transports and, with hermaily_mailer.webhook.secret, the webhook verifier.
 */
final class HermailyMailerBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->arrayNode('webhook')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('secret')->defaultNull()->info('Signing secret of the webhook (hmwh_...)')->end()
                        ->integerNode('tolerance')->defaultValue(WebhookSignatureVerifier::DEFAULT_TOLERANCE)->min(0)->info('Maximum signature age in seconds; 0 disables the check')->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * @param array{webhook: array{secret: ?string, tolerance: int}} $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();

        $services->set('hermaily.mailer.transport_factory', HermailyTransportFactory::class)
            ->args([
                new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                new Reference('http_client', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ])
            ->tag('mailer.transport_factory');

        $secret = $config['webhook']['secret'];
        if (null !== $secret && '' !== $secret) {
            $services->set(WebhookSignatureVerifier::class)
                ->args([$secret, $config['webhook']['tolerance']]);
            $services->set(WebhookParser::class)
                ->args([new Reference(WebhookSignatureVerifier::class)]);
        } else {
            $services->set(WebhookParser::class)->args([null]);
        }
    }
}
