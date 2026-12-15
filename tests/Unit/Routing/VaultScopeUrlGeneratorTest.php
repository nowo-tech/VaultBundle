<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\Routing;

use LogicException;
use Nowo\VaultBundle\EventListener\VaultScopeMountListener;
use Nowo\VaultBundle\Port\VaultAccessCheckerGate;
use Nowo\VaultBundle\Routing\VaultScopeRouteResolverInterface;
use Nowo\VaultBundle\Routing\VaultScopeUrlGenerator;
use Nowo\VaultBundle\Security\VaultAccessPolicyInterface;
use Nowo\VaultBundle\Tests\App\Routing\TestProjectScopeRoutes;
use Nowo\VaultBundle\Twig\VaultScopeUrlExtension;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * 2.7 `scopes.routes`: scope URLs on the host mounts, the fallback route, and the mount listener's scope mapping.
 */
final class VaultScopeUrlGeneratorTest extends TestCase
{
    private const ROUTES = [
        'scope_items' => ['path' => '/tools/vault/scopes/{scope}', 'name' => 'nowo_vault_scope_items'],
        'item_view'   => ['path' => '/tools/vault/items/{id}', 'name' => 'nowo_vault_item_view'],
    ];

    public function testMountedScopeUsesTheMountAndOtherScopesTheFallback(): void
    {
        $generator = $this->generator();

        self::assertSame('/projects/7/vault?folder=f1', $generator->generate(self::ROUTES, 'scope_items', 'project-7', ['folder' => 'f1', 'tag' => null, 'q' => '']));
        self::assertSame('/projects/7/vault/items/new/login', $generator->generate(self::ROUTES, 'scope_item_new', 'project-7', ['type' => 'login']));
        self::assertSame(['project_vault_health', ['id' => '7']], $generator->route(self::ROUTES, 'health', 'project-7'));
        self::assertSame('/tools/vault/scopes/org-1?page=2', $generator->generate(self::ROUTES, 'scope_items', 'org-1', ['page' => 2]));
        self::assertSame(['nowo_vault_scope_items', ['scope' => 'org-1']], $generator->route(self::ROUTES, 'scope_items', 'org-1'));
        self::assertSame([0, ['id' => '7']], $generator->mountFor('project-7'));
        self::assertNull($generator->mountFor('org-1'));
        self::assertSame('project-7', $generator->scopeFor(0, ['id' => '7']));
        self::assertSame('project_vault_catalogue', $generator->mountRouteName(0, 'catalogue'));
        self::assertCount(1, $generator->mounts());

        // The item pages: `id` becomes the route's `itemId` on the mount, the fallback route carries no scope.
        self::assertSame('/projects/7/vault/items/abc', $generator->generate(self::ROUTES, 'item_view', 'project-7', ['id' => 'abc']));
        self::assertSame('/projects/7/vault/items/abc/edit', $generator->generate(self::ROUTES, 'item_edit', 'project-7', ['id' => 'abc', 'q' => null]));
        self::assertSame('/tools/vault/items/abc', $generator->generate(self::ROUTES, 'item_view', 'org-1', ['id' => 'abc']));
        // A key that is not a mounted scope page keeps its own route (and its own name).
        self::assertSame('/twig/vault/scopes/org-1', (new VaultScopeUrlExtension($generator))->getFunctions()[0]->getCallable()(['scope_items' => ['path' => '', 'name' => 'twig_scope']], 'scope_items', 'org-1'));
    }

    public function testWithoutMountsEveryScopeUsesTheFallbackRoute(): void
    {
        $generator = new VaultScopeUrlGenerator($this->urlGenerator());

        self::assertSame('/tools/vault/scopes/project-7', $generator->generate(self::ROUTES, 'scope_items', 'project-7'));
        self::assertSame([], $generator->mounts());
    }

    public function testUnknownRouteKeyMountOrResolverFailLoudly(): void
    {
        $generator = $this->generator();
        try {
            $generator->route(self::ROUTES, 'catalogue', 'org-1');
            self::fail('Unknown fallback key.');
        } catch (LogicException $e) {
            self::assertStringContainsString('"catalogue"', $e->getMessage());
        }

        try {
            $generator->mountRouteName(3, 'scope_items');
            self::fail('Unknown mount.');
        } catch (LogicException $e) {
            self::assertStringContainsString('#3', $e->getMessage());
        }

        $broken = new VaultScopeUrlGenerator($this->urlGenerator(), [$this->mount('bad')], new ServiceLocator(['bad' => static fn (): stdClass => new stdClass()]));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(VaultScopeRouteResolverInterface::class);
        $broken->mountFor('project-7');
    }

    public function testResolverMissingFromTheLocatorFailsLoudly(): void
    {
        $this->expectException(LogicException::class);
        (new VaultScopeUrlGenerator($this->urlGenerator(), [$this->mount('missing')]))->scopeFor(0, []);
    }

    public function testMountListenerSetsTheScopeOrAnswers404(): void
    {
        $listener = $this->listener();

        $plain = new Request();
        $listener->onKernelController($this->event($plain));
        self::assertFalse($plain->attributes->has('scope'), 'Not a mounted route: untouched.');

        $mounted = new Request(attributes: [VaultScopeUrlGenerator::MOUNT_ATTRIBUTE => 0, 'id' => '7']);
        $listener->onKernelController($this->event($mounted));
        self::assertSame('project-7', $mounted->attributes->get('scope'));
        self::assertSame('7', $mounted->attributes->get('id'), 'No itemId: the host id stays.');

        // An item page: the controller argument `id` is the item id, the host prefix `id` was used for the scope.
        $item = new Request(attributes: [VaultScopeUrlGenerator::MOUNT_ATTRIBUTE => 0, 'id' => '7', 'itemId' => 'abc']);
        $listener->onKernelController($this->event($item));
        self::assertSame('project-7', $item->attributes->get('scope'));
        self::assertSame('abc', $item->attributes->get('id'));

        foreach (['0', '13', ['x']] as $id) {
            try {
                $listener->onKernelController($this->event(new Request(attributes: [VaultScopeUrlGenerator::MOUNT_ATTRIBUTE => 0, 'id' => $id])));
                self::fail('Refused or invalid mapping must answer 404.');
            } catch (AccessDeniedException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testRefusedMappingAnswersLikeANonMember(): void
    {
        $refused = static fn (): Request => new Request(attributes: [VaultScopeUrlGenerator::MOUNT_ATTRIBUTE => 0, 'id' => '0']);

        // Deny status 404 for a signed-in user with vault access: not found.
        try {
            $this->listener(404)->onKernelController($this->event($refused()));
            self::fail('404 expected.');
        } catch (NotFoundHttpException) {
            self::addToAssertionCount(1);
        }

        // Anonymous, or no vault access: access denied (the firewall entry point), whatever the deny status.
        foreach ([$this->listener(404, false), $this->listener(404, true, false), $this->listener(403, false)] as $listener) {
            try {
                $listener->onKernelController($this->event($refused()));
                self::fail('Access denied expected.');
            } catch (AccessDeniedException) {
                self::addToAssertionCount(1);
            }
        }
    }

    private function listener(int $denyStatus = 403, bool $signedIn = true, bool $allowed = true): VaultScopeMountListener
    {
        $policy = $this->createStub(VaultAccessPolicyInterface::class);
        $policy->method('allowsAccess')->willReturn($allowed);
        $storage = new TokenStorage();
        if ($signedIn) {
            $user = new InMemoryUser('alice', null, ['ROLE_USER']);
            $storage->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        }

        return new VaultScopeMountListener($this->generator(), new VaultAccessCheckerGate($policy), $storage, $denyStatus);
    }

    private function generator(): VaultScopeUrlGenerator
    {
        return new VaultScopeUrlGenerator(
            $this->urlGenerator(),
            [$this->mount(TestProjectScopeRoutes::class)],
            new ServiceLocator([TestProjectScopeRoutes::class => static fn (): TestProjectScopeRoutes => new TestProjectScopeRoutes()]),
        );
    }

    /**
     * @return array{prefix: string, name_prefix: string, resolver: string, requirements: array<string, string>}
     */
    private function mount(string $resolver): array
    {
        return ['prefix' => '/projects/{id}/vault', 'name_prefix' => 'project_vault', 'resolver' => $resolver, 'requirements' => ['id' => '\d+']];
    }

    private function urlGenerator(): UrlGenerator
    {
        $routes = new RouteCollection();
        $routes->add('nowo_vault_scope_items', new Route('/tools/vault/scopes/{scope}'));
        $routes->add('nowo_vault_item_view', new Route('/tools/vault/items/{id}'));
        $routes->add('twig_scope', new Route('/twig/vault/scopes/{scope}'));
        foreach (VaultScopeUrlGenerator::MOUNT_ROUTES as [$suffix, $name]) {
            $routes->add('project_vault_' . $name, new Route('/projects/{id}/vault' . $suffix));
        }

        return new UrlGenerator($routes, new RequestContext());
    }

    private function event(Request $request): ControllerEvent
    {
        return new ControllerEvent($this->createStub(HttpKernelInterface::class), static fn (): null => null, $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
