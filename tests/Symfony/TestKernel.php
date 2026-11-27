<?php

declare(strict_types=1);

namespace Hermaily\Mailer\Tests\Symfony;

use Hermaily\Mailer\Symfony\HermailyMailerBundle;
use Hermaily\Mailer\Webhook\WebhookParser;
use Hermaily\Mailer\Webhook\WebhookSignatureVerifier;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel;

final class TestKernel extends Kernel
{
    /** @param array<string, mixed> $hermailyConfig */
    public function __construct(private readonly string $dsn, private readonly array $hermailyConfig = [])
    {
        parent::__construct('test', true);
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new HermailyMailerBundle()];
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(function (ContainerBuilder $container): void {
            $container->register('test.recording_response_factory', RecordingResponseFactory::class);
            $container->register('logger', NullLogger::class);
            $container->loadFromExtension('framework', [
                'test' => true,
                'secret' => 'test',
                'http_method_override' => false,
                'handle_all_throwables' => true,
                'php_errors' => ['log' => true],
                'http_client' => ['mock_response_factory' => 'test.recording_response_factory'],
                'mailer' => ['dsn' => $this->dsn],
            ]);
            if ($this->hermailyConfig) {
                $container->loadFromExtension('hermaily_mailer', $this->hermailyConfig);
            }
        });
    }

    protected function build(ContainerBuilder $container): void
    {
        // Unused private services are removed on compilation; keep the ones the tests fetch.
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                foreach ([WebhookParser::class, WebhookSignatureVerifier::class] as $id) {
                    if ($container->hasDefinition($id)) {
                        $container->getDefinition($id)->setPublic(true);
                    }
                }
            }
        });
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/hermaily-mailer-tests/'.md5($this->dsn.serialize($this->hermailyConfig)).'/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/hermaily-mailer-tests/logs';
    }
}
