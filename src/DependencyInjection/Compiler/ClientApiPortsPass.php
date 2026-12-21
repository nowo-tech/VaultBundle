<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\DependencyInjection\Compiler;

use LogicException;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function is_string;
use function sprintf;

/**
 * 2.10.0: fails the container build when a service named by `client_api` (principal_resolver, context_policy, recent_check,
 * token_revoker, budgets.cache_pool) does not exist or does not implement its interface. A service built by a factory is
 * only checked for its existence.
 *
 * @internal
 */
final class ClientApiPortsPass implements CompilerPassInterface
{
    /** Container parameter: option => [service id, interface]. Set only when the API is on. */
    public const PARAMETER = 'nowo_vault.client_api.ports';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(self::PARAMETER)) {
            return;
        }

        /** @var array<string, array{0: string, 1: class-string}> $ports */
        $ports = $container->getParameter(self::PARAMETER);
        foreach ($ports as $option => [$id, $interface]) {
            if (!$container->has($id)) {
                throw new LogicException(sprintf('nowo_vault.client_api.%s names the service "%s", which does not exist.', $option, $id));
            }
            $definition = $container->findDefinition($id);
            if ($definition->getFactory() !== null || $definition->isSynthetic()) {
                continue;
            }

            $class = $definition->getClass();
            // A cache pool has the class of its parent definition here.
            while ($class === null && $definition instanceof ChildDefinition && $container->has($definition->getParent())) {
                $definition = $container->findDefinition($definition->getParent());
                $class      = $definition->getClass();
            }
            $class      = $container->getParameterBag()->resolveValue($class ?? $id);
            $reflection = is_string($class) ? $container->getReflectionClass($class, false) : null;
            if (!$reflection instanceof ReflectionClass || !$reflection->implementsInterface($interface)) {
                throw new LogicException(sprintf('nowo_vault.client_api.%s: the service "%s" must implement "%s".', $option, $id, $interface));
            }
        }
    }
}
