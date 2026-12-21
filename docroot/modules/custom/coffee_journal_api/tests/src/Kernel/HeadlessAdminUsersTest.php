<?php

declare(strict_types=1);

namespace Drupal\Tests\coffee_journal_api\Kernel;

use Drupal\coffee_journal_api\Controller\HeadlessAdminUsersController;
use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Routing\RouteMatch;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the front-end admin directory against Drupal's user storage and routes.
 */
#[Group('coffee_journal_api')]
final class HeadlessAdminUsersTest extends KernelTestBase {

  protected static $modules = ['system', 'user', 'coffee_journal_api'];

  public function testPermissionsAndOnboarding(): void {
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user']);
    $this->container->get('router.builder')->rebuild();
    User::create(['uid' => 1, 'name' => 'root', 'status' => 1])->save();
    Role::create(['id' => 'account_admin', 'label' => 'Account administrator'])
      ->grantPermission('administer users')->save();
    $admin = User::create(['name' => 'account admin', 'status' => 1, 'roles' => ['account_admin']]);
    $admin->save();
    $member = User::create(['name' => 'member', 'status' => 1, 'mail' => 'member@example.com']);
    $member->save();

    $access = $this->container->get('access_manager');
    $createRouteName = 'coffee_journal_api.headless_admin_user_create';
    $routeProvider = $this->container->get('router.route_provider');
    foreach (['coffee_journal_api.headless_admin_users', $createRouteName] as $routeName) {
      self::assertFalse($access->checkNamedRoute($routeName, [], new AnonymousUserSession()));
      self::assertFalse($access->checkNamedRoute($routeName, [], $member));
      self::assertTrue($access->checkNamedRoute($routeName, [], $admin));
      self::assertSame(['cookie'], $routeProvider->getRouteByName($routeName)->getOption('_auth'));
    }
    $post = Request::create('/api/v1/admin/users', 'POST');
    $sessionOptions = $this->container->get('session_configuration')->getOptions($post);
    $post->cookies->set($sessionOptions['name'], 'session-fixture');
    $routeMatch = new RouteMatch($createRouteName, $routeProvider->getRouteByName($createRouteName));
    self::assertFalse($access->check($routeMatch, $admin, $post));
    $post->headers->set('X-CSRF-Token', $this->container->get('csrf_token')->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY));
    self::assertTrue($access->check($routeMatch, $admin, $post));

    $this->container->get('current_user')->setAccount($admin);
    $controller = HeadlessAdminUsersController::create($this->container);
    $submit = static fn (array $input): JsonResponse => $controller->createUser(Request::create(
      '/api/v1/admin/users', 'POST', content: json_encode($input, JSON_THROW_ON_ERROR),
    ));
    foreach ([
      ['member', 'unused@example.com', 'name'],
      ['another-user', 'member@example.com', 'email'],
      ['another-user', 'not-an-email', 'email'],
    ] as [$name, $email, $field]) {
      $invalid = $submit(['name' => $name, 'email' => $email]);
      self::assertSame(422, $invalid->getStatusCode());
      self::assertArrayHasKey($field, $this->body($invalid)['error']['fields']);
    }

    $created = $submit([
      'name' => 'new-member',
      'email' => 'new@example.com',
      'roles' => ['account_admin'],
      'status' => 0,
      'pass' => 'caller-controlled password',
    ]);
    self::assertSame(201, $created->getStatusCode());
    self::assertStringContainsString('no-store', $created->headers->get('Cache-Control'));
    $data = $this->body($created)['data'];
    $newUser = User::load($data['user']['id']);
    self::assertSame(['authenticated'], $newUser->getRoles());
    self::assertTrue($newUser->isActive());
    self::assertFalse($this->container->get('password')->check('caller-controlled password', $newUser->getPassword()));
    self::assertMatchesRegularExpression('~/user/reset/' . $newUser->id() . '/[0-9]+/[^/]+$~', $data['setup_url']);

    for ($i = 0; $i < 24; $i++) {
      User::create(['name' => 'blocked-' . $i, 'status' => 0])->save();
    }
    $list = $this->body($controller->listing(Request::create('/api/v1/admin/users')))['data'];
    self::assertCount(25, $list['items']);
    self::assertFalse($list['items'][0]['active']);
    self::assertSame($data['user'], $list['items'][24]);
    $last = $this->body($controller->listing(Request::create('/api/v1/admin/users?before=' . $list['next_before'])))['data'];
    self::assertSame(['member', 'account admin', 'root'], array_column($last['items'], 'name'));
    self::assertNull($last['next_before']);
  }

  private function body(JsonResponse $response): array {
    return json_decode($response->getContent(), TRUE, flags: JSON_THROW_ON_ERROR);
  }

}
