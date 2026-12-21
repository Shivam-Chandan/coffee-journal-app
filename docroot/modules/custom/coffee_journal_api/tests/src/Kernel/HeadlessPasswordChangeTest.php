<?php

declare(strict_types=1);

namespace Drupal\Tests\coffee_journal_api\Kernel;

use Drupal\coffee_journal_api\Controller\HeadlessAuthController;
use Drupal\Core\Flood\DatabaseBackend;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Tests signed-in password changes against Drupal's real user storage.
 */
#[Group('coffee_journal_api')]
final class HeadlessPasswordChangeTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'coffee_journal_api'];

  /**
   * Ensures only a verified current password allows changing credentials.
   */
  public function testPasswordChange(): void {
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user']);
    $this->config('user.flood')->set('user_limit', 2)->save();
    $this->container->set('flood', new DatabaseBackend(
      $this->container->get('database'),
      $this->container->get('request_stack'),
      $this->container->get('datetime.time'),
    ));
    $old = 'old password fixture';
    $new = 'new password fixture';
    $account = User::create(['name' => 'member', 'status' => 1, 'pass' => $old]);
    $account->save();

    $session = $this->createMock(SessionInterface::class);
    $session->expects(self::once())->method('migrate');
    $this->container->set('session', $session);
    $controller = HeadlessAuthController::create($this->container);
    $submit = static fn (string $current, string $next) => $controller->changePassword(
      Request::create('/api/v1/auth/password-change', 'POST', content: json_encode([
        'current_password' => $current,
        'new_password' => $next,
      ], JSON_THROW_ON_ERROR))
    );

    self::assertSame(401, $submit($old, $new)->getStatusCode());
    $this->container->get('current_user')->setAccount($account);
    self::assertSame(422, $submit($old, str_repeat('é', 37))->getStatusCode());
    self::assertSame(422, $submit($old, $old)->getStatusCode());
    $wrong = $submit('wrong password', $new);
    self::assertSame(422, $wrong->getStatusCode());
    self::assertSame('incorrect_password', json_decode($wrong->getContent(), TRUE, flags: JSON_THROW_ON_ERROR)['error']['code']);
    self::assertSame(422, $submit('still wrong', $new)->getStatusCode());
    self::assertSame(429, $submit($old, $new)->getStatusCode());

    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $passwords = $this->container->get('password');
    self::assertTrue($passwords->check($old, $storage->loadUnchanged($account->id())->getPassword()));
    $this->container->get('flood')->clear('coffee_journal_api.password_change', $account->id());
    self::assertSame(200, $submit($old, $new)->getStatusCode());
    $updated = $storage->loadUnchanged($account->id());
    self::assertFalse($passwords->check($old, $updated->getPassword()));
    self::assertTrue($passwords->check($new, $updated->getPassword()));
  }

}
