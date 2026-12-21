<?php

declare(strict_types=1);

namespace Drupal\coffee_journal_api\Controller;

use Drupal\coffee_journal_api\Service\HeadlessPresenter;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Password\PasswordGeneratorInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Lists Drupal accounts and creates regular users for manual onboarding.
 */
final class HeadlessAdminUsersController extends ControllerBase {

  private const PAGE_SIZE = 25;

  public function __construct(
    private readonly HeadlessPresenter $presenter,
    private readonly PasswordGeneratorInterface $passwordGenerator,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('coffee_journal_api.presenter'),
      $container->get('password_generator'),
    );
  }

  /**
   * Returns a page of accounts, most recently created first.
   */
  public function listing(Request $request): JsonResponse {
    $before = $request->query->all()['before'] ?? NULL;
    if ($before !== NULL && (!is_string($before) || !preg_match('/^[1-9][0-9]{0,9}$/D', $before))) {
      return $this->presenter->error('invalid_cursor', 'Invalid user list cursor.', 400);
    }

    $storage = $this->entityTypeManager()->getStorage('user');
    // The route requires administer users, including for blocked accounts.
    $query = $storage->getQuery()->accessCheck(FALSE)
      ->condition('uid', 0, '>')->sort('uid', 'DESC')->range(0, self::PAGE_SIZE + 1);
    if ($before !== NULL) {
      $query->condition('uid', (int) $before, '<');
    }
    $matches = array_values($query->execute());
    $ids = array_slice($matches, 0, self::PAGE_SIZE);
    $users = $storage->loadMultiple($ids);
    $items = [];
    foreach ($ids as $id) {
      if (isset($users[$id])) {
        $items[] = $this->accountRow($users[$id]);
      }
    }
    return $this->presenter->response(['data' => [
      'items' => $items,
      'next_before' => count($matches) > self::PAGE_SIZE ? (int) end($ids) : NULL,
    ]]);
  }

  /**
   * Creates an account and returns its Drupal one-time login URL once.
   */
  public function createUser(Request $request): JsonResponse {
    $body = $request->getContent();
    if (strlen($body) > 4096) {
      return $this->presenter->error('too_large', 'The request is too large.', 413);
    }
    try {
      $input = json_decode($body, TRUE, 8, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      $input = NULL;
    }
    if (!is_array($input) || array_is_list($input)) {
      return $this->presenter->error('invalid_json', 'Submit a username and email as a JSON object.', 400);
    }

    $name = is_string($input['name'] ?? NULL) ? trim($input['name']) : '';
    $email = is_string($input['email'] ?? NULL) ? trim($input['email']) : '';
    $errors = [];
    if ($name === '') {
      $errors['name'] = 'Enter a username.';
    }
    elseif (str_contains($name, '@')) {
      $errors['name'] = 'Use a username without @. Email is a separate sign-in option.';
    }
    if ($email === '') {
      $errors['email'] = 'Enter an email address.';
    }
    if ($errors) {
      return $this->presenter->error('validation_failed', 'Check the account details.', 422, $errors);
    }

    // Only these two inputs are accepted; password, status and roles are not
    // caller-controlled. Drupal hashes the generated password before saving.
    /** @var \Drupal\user\UserInterface $user */
    $user = $this->entityTypeManager()->getStorage('user')->create([
      'name' => $name,
      'mail' => $email,
      'pass' => $this->passwordGenerator->generate(32),
      'status' => 1,
    ]);
    $violations = $user->validate();
    foreach ($violations as $violation) {
      $field = explode('.', $violation->getPropertyPath(), 2)[0];
      if ($field === 'name' || $field === 'mail') {
        $errors[$field === 'mail' ? 'email' : 'name'] ??= (string) $violation->getMessage();
      }
    }
    if (count($violations) > 0) {
      return $this->presenter->error('validation_failed', 'Check the account details.', 422, $errors);
    }

    $user->save();
    return $this->presenter->response(['data' => [
      'user' => $this->accountRow($user),
      'setup_url' => user_pass_reset_url($user),
    ]], 201);
  }

  /**
   * Returns only the account details needed by the directory.
   */
  private function accountRow(UserInterface $user): array {
    return [
      'id' => (int) $user->id(),
      'name' => $user->getAccountName(),
      'email' => (string) $user->getEmail(),
      'active' => $user->isActive(),
    ];
  }

}
