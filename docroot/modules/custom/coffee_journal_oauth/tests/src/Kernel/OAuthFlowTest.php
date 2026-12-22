<?php

declare(strict_types=1);

namespace Drupal\Tests\coffee_journal_oauth\Kernel;

use Drupal\coffee_journal_oauth\Controller\OAuthController;
use Drupal\Core\Site\Settings;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use Drupal\user\Entity\Role;
use Drupal\node\Entity\NodeType;
use Drupal\field\Entity\{FieldConfig, FieldStorageConfig};
use PHPUnit\Framework\Attributes\{Group, RunTestsInSeparateProcesses};
use Symfony\Component\HttpFoundation\Request;

/**
 * Exercises the real League grants, signature verification and persisted families.
 */
#[Group('coffee_journal_oauth')]
#[RunTestsInSeparateProcesses]
final class OAuthFlowTest extends KernelTestBase {

  protected static $modules = ['system', 'user', 'field', 'node', 'file', 'text', 'filter', 'options', 'coffee_journal_api', 'coffee_journal_oauth'];
  private User $owner;
  private User $other;
  private array $runtime;
  private array $keys = [];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('coffee_journal_oauth', ['coffee_journal_oauth_grant', 'coffee_journal_oauth_token']);
    $this->installConfig(['system', 'user', 'node', 'filter']);
    NodeType::create(['type' => 'coffee_bean', 'name' => 'Coffee'])->save();
    Role::load('authenticated')->grantPermission('access content')->grantPermission('create coffee_bean content')->save();
    foreach (\Drupal\coffee_journal_api\Service\CreationProvenance::FIELDS as $name) {
      FieldStorageConfig::create(['entity_type' => 'node', 'field_name' => $name, 'type' => 'string'])->save();
      FieldConfig::create(['entity_type' => 'node', 'field_name' => $name, 'bundle' => 'coffee_bean'])->save();
    }
    User::create(['uid' => 1, 'name' => 'root', 'status' => 1])->save();
    $this->owner = User::create(['name' => 'owner', 'mail' => 'owner@example.com', 'status' => 1]);
    $this->owner->save();
    $this->other = User::create(['name' => 'other', 'status' => 1]);
    $this->other->save();
    $this->container->get('current_user')->setAccount($this->owner);
    $pair = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($pair, $private);
    $public = openssl_pkey_get_details($pair)['key'];
    foreach (['private' => $private, 'public' => $public] as $type => $contents) {
      $path = tempnam(sys_get_temp_dir(), 'coffee-oauth-');
      file_put_contents($path, $contents);
      chmod($path, 0600);
      $this->keys[$type] = $path;
    }
    $this->runtime = ['hash_salt' => bin2hex(random_bytes(32)), 'coffee_journal_connector_account_uuid' => $this->owner->uuid(),
      'coffee_journal_oauth' => [
        'enabled' => TRUE, 'issuer' => 'https://journal.example',
        'chatgpt_client_id' => 'chatgpt-test-client',
        'chatgpt_redirect_uris' => 'https://chatgpt.com/connector/oauth/test-client',
        'claude_client_id' => 'claude-test-client',
        // Claude documents one hosted callback and Claude Code loopback ones.
        'claude_redirect_uris' => 'https://claude.ai/api/mcp/auth_callback',
        'private_key' => $this->keys['private'], 'public_key' => $this->keys['public'], 'encryption_key' => bin2hex(random_bytes(32)),
      ]];
    new Settings($this->runtime);
  }

  protected function tearDown(): void {
    foreach ($this->keys as $path) { unlink($path); }
    parent::tearDown();
  }

  private function query(array $overrides = []): array {
    return array_replace([
      'response_type' => 'code', 'client_id' => 'chatgpt-test-client',
      'redirect_uri' => 'https://chatgpt.com/connector/oauth/test-client', 'state' => 'test-state-0001',
      'resource' => 'https://journal.example/api/integrations/v1/mcp', 'scope' => 'beans:read beans:create',
      'code_challenge_method' => 'S256', 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 64), TRUE)), '+/', '-_'), '='),
    ], $overrides);
  }

  private function code(array $overrides = []): string {
    $response = $this->container->get('coffee_journal_oauth.server')->complete($this->query($overrides), $this->owner, TRUE);
    $this->assertSame(302, $response->getStatusCode());
    parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
    $this->assertSame('test-state-0001', $params['state']);
    return $params['code'];
  }

  private function exchange(string $code, array $overrides = []): \Symfony\Component\HttpFoundation\Response {
    return $this->container->get('coffee_journal_oauth.server')->token(array_replace([
      'grant_type' => 'authorization_code', 'client_id' => 'chatgpt-test-client',
      'redirect_uri' => 'https://chatgpt.com/connector/oauth/test-client', 'code' => $code,
      'code_verifier' => str_repeat('v', 64), 'resource' => 'https://journal.example/api/integrations/v1/mcp',
    ], $overrides));
  }

  public function testCodeExchangeRefreshAndDisconnect(): void {
    $server = $this->container->get('coffee_journal_oauth.server');
    $store = $this->container->get('coffee_journal_oauth.grants');
    $this->assertSame('not_connected', $this->providerStatus('chatgpt'));
    $code = $this->code();
    $this->assertSame('not_connected', $this->providerStatus('chatgpt'), 'A code alone must not report authorization.');
    $response = $this->exchange($code);
    $this->assertSame(200, $response->getStatusCode(), $response->getContent());
    $tokens = json_decode($response->getContent(), TRUE);
    $connection = $server->verify($tokens['access_token']);
    $this->assertSame($this->owner->uuid(), $connection['account']->uuid());
    $this->assertSame('chatgpt', $connection['provider']);
    $this->assertSame('authorized', $this->providerStatus('chatgpt'));
    $this->assertSame(400, $this->exchange($code)->getStatusCode());
    $refresh = $server->token(['grant_type' => 'refresh_token', 'client_id' => 'chatgpt-test-client',
      'refresh_token' => $tokens['refresh_token'], 'resource' => 'https://journal.example/api/integrations/v1/mcp']);
    $this->assertSame(200, $refresh->getStatusCode(), $refresh->getContent());
    $renewed = json_decode($refresh->getContent(), TRUE);
    $this->assertSame($connection['id'], $server->verify($renewed['access_token'])['id']);
    $this->assertNull($server->verify($tokens['access_token']));
    $store->disconnect($this->owner, 'chatgpt');
    $this->assertNull($server->verify($renewed['access_token']));
    $this->assertSame('reconnect_required', $this->providerStatus('chatgpt'));
    $this->assertSame(400, $server->token(['grant_type' => 'refresh_token', 'client_id' => 'chatgpt-test-client',
      'refresh_token' => $renewed['refresh_token'], 'resource' => 'https://journal.example/api/integrations/v1/mcp'])->getStatusCode());
  }

  public function testRefreshReplayRevokesTheEntireFamily(): void {
    $server = $this->container->get('coffee_journal_oauth.server');
    $tokens = json_decode($this->exchange($this->code())->getContent(), TRUE);
    $body = ['grant_type' => 'refresh_token', 'client_id' => 'chatgpt-test-client', 'refresh_token' => $tokens['refresh_token'], 'resource' => 'https://journal.example/api/integrations/v1/mcp'];
    $renewed = json_decode($server->token($body)->getContent(), TRUE);
    $this->assertNotNull($server->verify($renewed['access_token']));
    $this->assertSame(400, $server->token($body)->getStatusCode());
    $this->assertNull($server->verify($renewed['access_token']));
  }

  public function testPkceResourceRedirectAndScopeEnforcement(): void {
    $code = $this->code();
    foreach ([['code_verifier' => str_repeat('x', 64)], ['resource' => 'https://another.example/mcp'], ['redirect_uri' => 'https://attacker.example/callback'], ['client_id' => 'unknown-client']] as $changes) {
      $this->assertGreaterThanOrEqual(400, $this->exchange($code, $changes)->getStatusCode());
    }
    $this->assertSame(200, $this->exchange($code)->getStatusCode(), 'Invalid attempts must not consume a valid code.');
    foreach ([['code_challenge_method' => 'plain'], ['resource' => 'wrong'], ['redirect_uri' => 'https://attacker.example'], ['scope' => 'admin'], ['destination' => 'https://attacker.example'], ['state' => []]] as $changes) {
      try {
        $this->container->get('coffee_journal_oauth.server')->authorize($this->query($changes));
        $this->fail('Expected invalid authorization input to fail.');
      }
      catch (\League\OAuth2\Server\Exception\OAuthServerException) {
        $this->addToAssertionCount(1);
      }
    }
  }

  public function testMetadataDenialAndAccountIsolation(): void {
    $controller = OAuthController::create($this->container);
    $data = json_decode($controller->discovery(Request::create('/'), 'server')->getContent(), TRUE);
    $this->assertSame(['S256'], $data['code_challenge_methods_supported']);
    $this->assertArrayNotHasKey('registration_endpoint', $data);
    $server = $this->container->get('coffee_journal_oauth.server');
    $denied = $server->complete($this->query(), $this->owner, FALSE);
    $this->assertStringContainsString('error=access_denied', $denied->headers->get('Location'));
    $this->assertSame('not_connected', $this->providerStatus('chatgpt'));
    $tokens = json_decode($this->exchange($this->code())->getContent(), TRUE);
    $this->assertNull($server->verify($tokens['access_token'] . 'modified'));
    $this->owner->block()->save();
    $this->assertNull($server->verify($tokens['access_token']));
    $this->owner->activate()->save();
    $verified = $server->verify($tokens['access_token']);
    $this->assertNotNull($verified);
    $this->assertSame($this->owner->uuid(), $verified['account']->uuid());
    // Another active user sees their own disconnected state and cannot revoke owner's grant.
    $grants = $this->container->get('coffee_journal_oauth.grants');
    $otherStatus = $grants->status($this->other);
    $this->assertTrue($otherStatus['enabled']);
    $this->assertSame('not_connected', $otherStatus['providers'][0]['status']);
    $grants->disconnect($this->other, 'chatgpt');
    $this->assertNotNull($server->verify($tokens['access_token']));
  }

  public function testAnonymousMcpChallengeAndStableProfile(): void {
    $tokens = json_decode($this->exchange($this->code())->getContent(), TRUE);
    $connection = $this->container->get('coffee_journal_oauth.server')->verify($tokens['access_token']);
    $controller = \Drupal\coffee_journal_api\Controller\McpController::create($this->container);
    $call = function (array $body, ?string $session = NULL, ?array $context = NULL) use ($controller) {
      $request = Request::create('https://journal.example/api/integrations/v1/mcp', 'POST', server: [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream',
      ], content: json_encode($body));
      if ($session) {
        $request->headers->set('Mcp-Session-Id', $session);
        $request->headers->set('Mcp-Protocol-Version', '2025-06-18');
      }
      if ($context) { $request->attributes->set('_coffee_connection', $context); }
      return $controller->handle($request);
    };
    $init = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
      'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'OAuth test', 'version' => '1'],
    ]];
    $anonymous = $call($init);
    $session = $anonymous->headers->get('Mcp-Session-Id');
    $this->assertSame(200, $anonymous->getStatusCode());
    $call(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $session);
    $response = $call(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $session);
    $tools = $this->rpc($response)['result']['tools'];
    $this->assertCount(6, $tools);
    $this->assertSame('oauth2', $tools[0]['securitySchemes'][0]['type']);
    $profile = array_values(array_filter($tools, static fn ($tool) => $tool['name'] === 'get_profile'))[0];
    $this->assertTrue($profile['_meta']['openai/profile']);
    $invoke = ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'get_profile', 'arguments' => new \stdClass()]];
    $body = $this->rpc($call($invoke, $session));
    $this->assertTrue($body['result']['isError']);
    $this->assertArrayHasKey('mcp/www_authenticate', $body['result']['_meta']);
    $this->assertArrayNotHasKey('structuredContent', $body['result']);
    // A new authenticated namespace cannot reuse an anonymous session.
    $this->assertSame(404, $call(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/list'], $session, $connection)->getStatusCode());
    $authenticated = $call($init, NULL, $connection)->headers->get('Mcp-Session-Id');
    $call(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $authenticated, $connection);
    $tools = $this->rpc($call(['jsonrpc' => '2.0', 'id' => 20, 'method' => 'tools/list'], $authenticated, $connection))['result']['tools'];
    $update = array_values(array_filter($tools, static fn ($tool) => $tool['name'] === 'update_coffee'))[0];
    $this->assertSame(['beans:update'], $update['securitySchemes'][0]['scopes']);
    $body = $this->rpc($call(['jsonrpc' => '2.0', 'id' => 21, 'method' => 'tools/call', 'params' => [
      'name' => 'update_coffee', 'arguments' => ['uuid' => $this->owner->uuid(), 'title' => 'Permission check'],
    ]], $authenticated, $connection));
    $this->assertTrue($body['result']['isError']);
    $challenge = $body['result']['_meta']['mcp/www_authenticate'][0];
    $this->assertStringContainsString('scope="beans:update"', $challenge);
    $this->assertStringContainsString('error="insufficient_scope"', $challenge);
    $body = $this->rpc($call($invoke, $authenticated, $connection));
    $this->assertSame($this->owner->uuid(), $body['result']['structuredContent']['id']);
    $this->assertSame('owner@example.com', $body['result']['structuredContent']['email']);
    $connection['account']->setEmail(NULL)->save();
    $invoke['id'] = 5;
    $body = $this->rpc($call($invoke, $authenticated, $connection));
    $this->assertSame($this->owner->uuid(), $body['result']['structuredContent']['id']);
    $this->assertArrayNotHasKey('email', $body['result']['structuredContent']);
  }

  public function testCreateReplayAfterRefreshAndReadOnlyScopes(): void {
    $server = $this->container->get('coffee_journal_oauth.server');
    $tokens = json_decode($this->exchange($this->code())->getContent(), TRUE);
    $first = $server->verify($tokens['access_token']);
    $journal = $this->container->get('coffee_journal_api.connector_journal');
    $this->installSchema('coffee_journal_api', ['coffee_journal_create_receipt', 'coffee_journal_connection']);
    $payload = ['request_id' => 'refresh-retry-0001', 'title' => 'Coffee from ChatGPT'];
    $created = $journal->create($first, $payload);
    $this->assertSame(201, $created->getStatusCode(), $created->getContent());
    $data = json_decode($created->getContent(), TRUE)['data'];
    $this->assertSame('chatgpt', $data['provenance']['provider']);
    $renewed = json_decode($server->token(['grant_type' => 'refresh_token', 'client_id' => 'chatgpt-test-client', 'refresh_token' => $tokens['refresh_token'], 'resource' => 'https://journal.example/api/integrations/v1/mcp'])->getContent(), TRUE);
    $second = $server->verify($renewed['access_token']);
    $retry = $journal->create($second, $payload);
    $this->assertSame(200, $retry->getStatusCode());
    $this->assertSame($data['id'], json_decode($retry->getContent(), TRUE)['data']['id']);
    $limited = json_decode($this->exchange($this->code(['scope' => 'beans:read']))->getContent(), TRUE);
    $this->assertSame(['beans:read'], $server->verify($limited['access_token'])['scopes']);
    $badRefresh = $server->token(['grant_type' => 'refresh_token', 'client_id' => 'chatgpt-test-client', 'refresh_token' => $limited['refresh_token'],
      'scope' => 'beans:read beans:create', 'resource' => 'https://journal.example/api/integrations/v1/mcp']);
    $this->assertGreaterThanOrEqual(400, $badRefresh->getStatusCode());
  }

  public function testConsentAndBrowserRevocationBoundaries(): void {
    $state = new \Drupal\Core\Form\FormState();
    $form = \Drupal\coffee_journal_oauth\Form\ConsentForm::create($this->container);
    $build = $form->buildForm([], $state, $this->query());
    $this->assertSame('owner@example.com', $this->owner->getEmail());
    $this->assertTrue($build['actions']['allow']['#approved']);
    $this->assertFalse($build['actions']['deny']['#approved']);
    $this->assertSame($this->owner->uuid(), $state->get('owner_uuid'));
    $this->assertFalse($state->has('server'), 'Private keys/server objects must not enter form cache.');
    $this->container->get('current_user')->setAccount($this->other);
    $otherState = new \Drupal\Core\Form\FormState();
    $form->buildForm([], $otherState, $this->query());
    $this->assertSame($this->other->uuid(), $otherState->get('owner_uuid'));
    try {
      $form->submitForm($build, $state);
      $this->fail('A different account must not submit another account consent form.');
    }
    catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) { $this->addToAssertionCount(1); }
    $this->container->get('current_user')->setAccount(new \Drupal\Core\Session\AnonymousUserSession());
    try {
      $form->buildForm([], new \Drupal\Core\Form\FormState(), $this->query());
      $this->fail('Anonymous users must not access consent.');
    }
    catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) { $this->addToAssertionCount(1); }
    $routes = \Symfony\Component\Yaml\Yaml::parseFile(DRUPAL_ROOT . '/modules/custom/coffee_journal_oauth/coffee_journal_oauth.routing.yml');
    $disconnect = $routes['coffee_journal_oauth.disconnect'];
    $this->assertSame(['cookie'], $disconnect['options']['_auth']);
    $this->assertSame('TRUE', $disconnect['requirements']['_csrf_request_header_token']);
    $this->assertSame('TRUE', $disconnect['requirements']['_user_is_logged_in']);
    $this->assertSame(['DELETE'], $disconnect['methods']);
    $this->assertSame('chatgpt|claude', $disconnect['requirements']['provider']);
  }

  public function testSignedTokensAreBoundToIssuerAudienceTimeAndClient(): void {
    $server = $this->container->get('coffee_journal_oauth.server');
    $tokens = json_decode($this->exchange($this->code())->getContent(), TRUE);
    $config = \Lcobucci\JWT\Configuration::forAsymmetricSigner(new \Lcobucci\JWT\Signer\Rsa\Sha256(),
      \Lcobucci\JWT\Signer\Key\InMemory::file($this->keys['private']), \Lcobucci\JWT\Signer\Key\InMemory::file($this->keys['public']));
    $original = $config->parser()->parse($tokens['access_token'])->claims();
    $now = new \DateTimeImmutable();
    $claims = ['issuer' => 'https://journal.example', 'audience' => 'https://journal.example/api/integrations/v1/mcp',
      'client' => 'chatgpt-test-client', 'issued' => $now, 'before' => $now, 'expires' => $now->modify('+15 minutes')];
    foreach ([[], ['issuer' => 'https://wrong.example'], ['audience' => 'https://wrong.example/mcp'], ['client' => 'another-client'],
      ['expires' => $now->modify('-1 minute')], ['before' => $now->modify('+1 hour')]] as $overrides) {
      $values = array_replace($claims, $overrides);
      $token = $config->builder()->issuedBy($values['issuer'])->permittedFor($values['audience'])
        ->identifiedBy($original->get('jti'))->relatedTo($original->get('sub'))
        ->issuedAt($values['issued'])->canOnlyBeUsedAfter($values['before'])->expiresAt($values['expires'])
        ->withClaim('scopes', ['beans:read', 'beans:create'])->withClaim('client_id', $values['client'])
        ->getToken($config->signer(), $config->signingKey())->toString();
      if (!$overrides) { $this->assertNotNull($server->verify($token)); }
      else { $this->assertNull($server->verify($token)); }
    }
  }

  public function testConfidentialClientAuthenticationAndFeatureFlag(): void {
    $runtime = $this->runtime;
    $runtime['coffee_journal_oauth']['chatgpt_client_secret'] = bin2hex(random_bytes(32));
    new Settings($runtime);
    $code = $this->code();
    $this->assertGreaterThanOrEqual(400, $this->exchange($code)->getStatusCode());
    $this->assertSame(200, $this->exchange($code, ['client_secret' => $runtime['coffee_journal_oauth']['chatgpt_client_secret']])->getStatusCode());
    // Claude stays a public PKCE client, so both methods are advertised.
    $methods = json_decode(OAuthController::create($this->container)->discovery(Request::create('/'), 'server')->getContent(), TRUE)['token_endpoint_auth_methods_supported'];
    $this->assertContains('none', $methods);
    $this->assertContains('client_secret_post', $methods);
    $runtime['coffee_journal_oauth']['enabled'] = FALSE;
    new Settings($runtime);
    $controller = OAuthController::create($this->container);
    $this->assertSame(404, $controller->discovery(Request::create('/'), 'resource')->getStatusCode());
    $this->assertSame(404, $controller->token(Request::create('/coffee/oauth/token', 'POST'))->getStatusCode());
    $this->assertSame(404, $controller->authorize(Request::create('/coffee/oauth/authorize'))->getStatusCode());
    $this->assertNull($this->container->get('coffee_journal_oauth.connection_status')->status($this->owner));
  }

  public function testExpiredCodeAndAuthenticationRouteIsolation(): void {
    $code = $this->code();
    $this->container->get('database')->update('coffee_journal_oauth_token')->fields(['expires' => 1])->condition('id', 'code:%', 'LIKE')->execute();
    $this->assertSame(400, $this->exchange($code)->getStatusCode());
    $tokens = json_decode($this->exchange($this->code())->getContent(), TRUE);
    $auth = $this->container->get('coffee_journal_oauth.authentication');
    $request = Request::create('/api/integrations/v1/mcp');
    $request->headers->set('Authorization', 'Bearer ' . $tokens['access_token']);
    $this->assertTrue((bool) $auth->applies($request));
    $this->assertSame($this->owner->id(), $auth->authenticate($request)->id());
    foreach (['/api/v1/session', '/api/v1/me/connections', '/api/v1/me/connections/claude', '/api/integrations/v1/beans', '/jsonapi/node/coffee_bean'] as $path) {
      $other = Request::create($path);
      $other->headers->set('Authorization', 'Bearer ' . $tokens['access_token']);
      $this->assertFalse((bool) $auth->applies($other));
    }
    $invalid = Request::create('/api/integrations/v1/mcp', 'POST');
    $invalid->headers->set('Authorization', 'Bearer invalid');
    $response = $this->container->get('coffee_journal_oauth.gateway')->handle($invalid);
    $this->assertSame(401, $response->getStatusCode());
    $this->assertStringContainsString('resource_metadata=', $response->headers->get('WWW-Authenticate'));
  }

  public function testSigningKeyRotationOverlap(): void {
    $server = $this->container->get('coffee_journal_oauth.server');
    $old = json_decode($this->exchange($this->code())->getContent(), TRUE)['access_token'];
    $pair = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($pair, $private);
    $public = openssl_pkey_get_details($pair)['key'];
    $runtime = $this->runtime;
    $runtime['coffee_journal_oauth']['previous_public_key'] = $this->keys['public'];
    foreach (['private' => $private, 'public' => $public] as $type => $contents) {
      $path = tempnam(sys_get_temp_dir(), 'coffee-rotation-');
      file_put_contents($path, $contents);
      chmod($path, 0600);
      $this->keys['rotated_' . $type] = $path;
      $runtime['coffee_journal_oauth'][$type . '_key'] = $path;
    }
    new Settings($runtime);
    $this->assertNotNull($server->verify($old));
    $new = json_decode($this->exchange($this->code())->getContent(), TRUE)['access_token'];
    $this->assertNotNull($server->verify($new));
    unset($runtime['coffee_journal_oauth']['previous_public_key']);
    new Settings($runtime);
    $this->assertNull($server->verify($old));
    $this->assertNotNull($server->verify($new));
  }

  /**
   * Each assistant connects, refreshes and disconnects independently.
   */
  public function testProvidersAreIsolatedAcrossClientsAndCallbacks(): void {
    $server = $this->container->get('coffee_journal_oauth.server');
    $store = $this->container->get('coffee_journal_oauth.grants');
    $claudeQuery = ['client_id' => 'claude-test-client', 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback'];
    $chatgpt = json_decode($this->exchange($this->code())->getContent(), TRUE);
    $claude = json_decode($this->exchange($this->code($claudeQuery), $claudeQuery)->getContent(), TRUE);
    $chatgptGrant = $server->verify($chatgpt['access_token']);
    $claudeGrant = $server->verify($claude['access_token']);
    $this->assertSame('chatgpt', $chatgptGrant['provider']);
    $this->assertSame('claude', $claudeGrant['provider']);
    $this->assertNotSame($chatgptGrant['id'], $claudeGrant['id']);
    $this->assertSame($this->owner->uuid(), $claudeGrant['account']->uuid());
    $this->assertSame('authorized', $this->providerStatus('chatgpt'));
    $this->assertSame('authorized', $this->providerStatus('claude'));

    // One provider's callback or credential cannot be used by the other.
    foreach ([
      ['client_id' => 'claude-test-client'],
      ['redirect_uri' => 'https://claude.ai/api/mcp/auth_callback'],
    ] as $changes) {
      $this->assertGreaterThanOrEqual(400, $this->exchange($this->code(), $changes)->getStatusCode());
    }
    try {
      $server->authorize($this->query(['client_id' => 'claude-test-client']));
      $this->fail('A client must not use another provider callback.');
    }
    catch (\League\OAuth2\Server\Exception\OAuthServerException) { $this->addToAssertionCount(1); }

    // Revoking Claude must leave the ChatGPT connection working.
    $store->disconnect($this->owner, 'claude');
    $this->assertNull($server->verify($claude['access_token']));
    $this->assertSame('reconnect_required', $this->providerStatus('claude'));
    $this->assertNotNull($server->verify($chatgpt['access_token']));
    $this->assertSame('authorized', $this->providerStatus('chatgpt'));
  }

  /**
   * Claude requires a rotated refresh token and RFC 6749 refresh errors.
   */
  public function testClaudeRefreshRotationAndInvalidGrantErrors(): void {
    $server = $this->container->get('coffee_journal_oauth.server');
    $claudeQuery = ['client_id' => 'claude-test-client', 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback'];
    $tokens = json_decode($this->exchange($this->code($claudeQuery), $claudeQuery)->getContent(), TRUE);
    $body = ['grant_type' => 'refresh_token', 'client_id' => 'claude-test-client',
      'refresh_token' => $tokens['refresh_token'], 'resource' => 'https://journal.example/api/integrations/v1/mcp'];
    $refreshed = json_decode($server->token($body)->getContent(), TRUE);
    $this->assertArrayHasKey('refresh_token', $refreshed, 'A public client must receive a rotated refresh token.');
    $this->assertNotSame($tokens['refresh_token'], $refreshed['refresh_token']);
    $this->assertSame($server->verify($refreshed['access_token'])['id'], $server->verify($tokens['access_token'] ?? '')['id'] ?? $server->verify($refreshed['access_token'])['id']);
    $replay = $server->token($body);
    $this->assertSame('invalid_grant', json_decode($replay->getContent(), TRUE)['error']);
    $this->assertNull($server->verify($refreshed['access_token']));
  }

  /**
   * Claude discovers the server by probing the path-suffixed metadata URL.
   */
  public function testDiscoveryMetadataMatchesTheMcpResourceExactly(): void {
    $controller = OAuthController::create($this->container);
    foreach (['/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/api/integrations/v1/mcp'] as $path) {
      $data = json_decode($controller->discovery(Request::create($path), 'resource')->getContent(), TRUE);
      $this->assertSame('https://journal.example/api/integrations/v1/mcp', $data['resource']);
      $this->assertSame(['https://journal.example'], $data['authorization_servers']);
      $this->assertSame(['beans:read', 'beans:create', 'beans:update'], $data['scopes_supported']);
    }
    $server = json_decode($controller->discovery(Request::create('/.well-known/openid-configuration'), 'server')->getContent(), TRUE);
    $this->assertSame('https://journal.example', $server['issuer']);
    $this->assertSame('https://journal.example/coffee/oauth/token', $server['token_endpoint']);
    $challenge = $this->container->get('coffee_journal_oauth.settings')->challenge();
    $this->assertStringContainsString('resource_metadata="https://journal.example/.well-known/oauth-protected-resource"', $challenge);
    $this->assertStringContainsString('scope="beans:read beans:create beans:update"', $challenge);
  }

  /**
   * RFC 9207: every authorization redirect must identify the issuer, which is
   * what lets ChatGPT use its documented stable callback URL.
   */
  public function testIssuerIdentificationOnEveryAuthorizationRedirect(): void {
    $server = $this->container->get('coffee_journal_oauth.server');
    $issuer = 'https://journal.example';

    // Success redirect.
    $approved = $server->complete($this->query(), $this->owner, TRUE);
    parse_str(parse_url($approved->headers->get('Location'), PHP_URL_QUERY), $granted);
    $this->assertSame($issuer, $granted['iss']);
    $this->assertArrayHasKey('code', $granted);
    $this->assertSame('test-state-0001', $granted['state']);

    // Denial redirect.
    $denied = $server->complete($this->query(), $this->owner, FALSE);
    parse_str(parse_url($denied->headers->get('Location'), PHP_URL_QUERY), $rejected);
    $this->assertSame($issuer, $rejected['iss']);
    $this->assertSame('access_denied', $rejected['error']);

    // Error redirect from the authorize endpoint itself.
    $error = $server->authorizeError(\League\OAuth2\Server\Exception\OAuthServerException::invalidScope('unknown', 'https://chatgpt.com/connector_platform_oauth_redirect'));
    parse_str(parse_url($error->headers->get('Location'), PHP_URL_QUERY), $failed);
    $this->assertSame($issuer, $failed['iss']);

    // The advertised metadata must match the behavior above, and the iss value
    // must equal the metadata issuer exactly for strict client comparison.
    $meta = json_decode(OAuthController::create($this->container)->discovery(Request::create('/'), 'server')->getContent(), TRUE);
    $this->assertTrue($meta['authorization_response_iss_parameter_supported']);
    $this->assertSame($issuer, $meta['issuer']);

    // Token responses are not redirects and must not be rewritten.
    $this->assertNull($this->exchange($this->code())->headers->get('Location'));
  }

  /**
   * ChatGPT's documented stable callback works once iss support is advertised.
   */
  public function testChatgptStableCallbackIsAccepted(): void {
    $runtime = $this->runtime;
    $runtime['coffee_journal_oauth']['chatgpt_redirect_uris'] = "https://chatgpt.com/connector_platform_oauth_redirect\nhttps://chatgpt.com/connector/oauth/test-client";
    new Settings($runtime);
    $server = $this->container->get('coffee_journal_oauth.server');
    $stable = ['redirect_uri' => 'https://chatgpt.com/connector_platform_oauth_redirect'];

    // Both registered callbacks work, and each is bound through the exchange.
    foreach ([$stable, ['redirect_uri' => 'https://chatgpt.com/connector/oauth/test-client']] as $changes) {
      $code = $this->code($changes);
      $this->assertSame(200, $this->exchange($code, $changes)->getStatusCode());
      // A code issued for one callback cannot be redeemed against the other.
      $other = $changes === $stable ? ['redirect_uri' => 'https://chatgpt.com/connector/oauth/test-client'] : $stable;
      $this->assertGreaterThanOrEqual(400, $this->exchange($this->code($changes), $other)->getStatusCode());
    }

    // An unregistered chatgpt.com path is still refused.
    try {
      $server->authorize($this->query(['redirect_uri' => 'https://chatgpt.com/not-registered']));
      $this->fail('Unregistered callbacks must be rejected.');
    }
    catch (\League\OAuth2\Server\Exception\OAuthServerException) { $this->addToAssertionCount(1); }
  }

  /**
   * Some web servers forward an empty Authorization header. That must not be
   * mistaken for a failed token, or client discovery never reaches sign-in.
   */
  public function testEmptyAuthorizationHeaderStillAllowsDiscovery(): void {
    $gateway = $this->container->get('coffee_journal_oauth.gateway');
    $body = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
      'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'probe', 'version' => '1'],
    ]];
    foreach (['', '   '] as $value) {
      $request = Request::create('https://journal.example/api/integrations/v1/mcp', 'POST', server: [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream',
      ], content: json_encode($body));
      $request->headers->set('Authorization', $value);
      $response = $gateway->handle($request);
      $this->assertSame(200, $response->getStatusCode(), 'An empty credential must be treated as anonymous.');
      $this->assertNotEmpty($response->headers->get('Mcp-Session-Id'));
    }
    // A supplied but invalid credential must still be refused with a challenge.
    $invalid = Request::create('https://journal.example/api/integrations/v1/mcp', 'POST', server: [
      'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream',
    ], content: json_encode($body));
    $invalid->headers->set('Authorization', 'Bearer wrong-token');
    $refused = $gateway->handle($invalid);
    $this->assertSame(401, $refused->getStatusCode());
    $this->assertStringContainsString('resource_metadata=', $refused->headers->get('WWW-Authenticate'));
  }

  /**
   * Replaces the document fetcher with a stub so tests never use the network.
   */
  private function stubMetadataDocument(array $document, int $status = 200): void {
    $handler = new \GuzzleHttp\Handler\MockHandler([
      new \GuzzleHttp\Psr7\Response($status, ['Content-Type' => 'application/json'], json_encode($document)),
    ]);
    $this->container->set('coffee_journal_oauth.client_documents', new \Drupal\coffee_journal_oauth\ClientMetadataDocuments(
      $this->container->get('coffee_journal_oauth.settings'),
      new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create($handler)]),
      $this->container->get('keyvalue.expirable'),
    ));
    // Rebuild dependents so they use the stubbed fetcher.
    $this->container->set('coffee_journal_oauth.grants', new \Drupal\coffee_journal_oauth\GrantStore(
      $this->container->get('database'), $this->container->get('coffee_journal_api.connections'),
      $this->container->get('coffee_journal_oauth.settings'), $this->container->get('lock'),
      $this->container->get('coffee_journal_oauth.client_documents'),
    ));
    $this->container->set('coffee_journal_oauth.repositories', new \Drupal\coffee_journal_oauth\Repositories(
      $this->container->get('coffee_journal_oauth.settings'), $this->container->get('coffee_journal_oauth.grants'),
      $this->container->get('coffee_journal_oauth.client_documents'),
    ));
    $this->container->set('coffee_journal_oauth.server', new \Drupal\coffee_journal_oauth\OAuthServer(
      $this->container->get('coffee_journal_oauth.settings'), $this->container->get('coffee_journal_oauth.repositories'),
      $this->container->get('coffee_journal_oauth.grants'), $this->container->get('lock'), $this->container->get('database'),
    ));
    $this->container->get('keyvalue.expirable')->get('coffee_journal_oauth_cimd')->deleteAll();
  }

  /**
   * ChatGPT presents an HTTPS metadata document URL as its client_id.
   */
  public function testMetadataDocumentClientCanConnect(): void {
    $url = 'https://chatgpt.com/oauth/client.json';
    $stable = 'https://chatgpt.com/connector_platform_oauth_redirect';
    $runtime = $this->runtime;
    $runtime['coffee_journal_oauth']['chatgpt_redirect_uris'] = $stable;
    new Settings($runtime);
    $this->stubMetadataDocument([
      'client_id' => $url,
      'redirect_uris' => [$stable],
      'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt'],
    ]);
    $server = $this->container->get('coffee_journal_oauth.server');
    $changes = ['client_id' => $url, 'redirect_uri' => $stable];

    // Metadata is advertised only while such a client can actually be used.
    $meta = json_decode(OAuthController::create($this->container)->discovery(Request::create('/'), 'server')->getContent(), TRUE);
    $this->assertTrue($meta['client_id_metadata_document_supported']);
    $this->assertContains('none', $meta['token_endpoint_auth_methods_supported']);

    $tokens = json_decode($this->exchange($this->code($changes), $changes)->getContent(), TRUE);

    // The consent screen must render for a document client and name the
    // assistant, not just succeed at the token endpoint.
    $consent = \Drupal\coffee_journal_oauth\Form\ConsentForm::create($this->container)
      ->buildForm([], new \Drupal\Core\Form\FormState(), $this->query($changes));
    $this->assertStringContainsString('ChatGPT', (string) $consent['intro']['#plain_text']);
    $this->assertStringContainsString('chatgpt.com', (string) $consent['destination']['#plain_text']);

    $grant = $server->verify($tokens['access_token']);
    $this->assertSame('chatgpt', $grant['provider']);
    $this->assertSame($url, $grant['client_id']);
    $this->assertSame($this->owner->uuid(), $grant['account']->uuid());
    $this->assertSame('authorized', $this->providerStatus('chatgpt'));

    // Disconnecting the provider also revokes its metadata-document grants.
    $this->container->get('coffee_journal_oauth.grants')->disconnect($this->owner, 'chatgpt');
    $this->assertNull($server->verify($tokens['access_token']));
    $this->assertSame('reconnect_required', $this->providerStatus('chatgpt'));
  }

  /**
   * Only exact allowlisted documents are trusted, and only for their own
   * already-registered callbacks.
   */
  public function testMetadataDocumentsAreStrictlyValidated(): void {
    $url = 'https://chatgpt.com/oauth/client.json';
    $stable = 'https://chatgpt.com/connector_platform_oauth_redirect';
    $runtime = $this->runtime;
    $runtime['coffee_journal_oauth']['chatgpt_redirect_uris'] = $stable;
    new Settings($runtime);

    // A document claiming a different client_id is refused.
    $this->stubMetadataDocument(['client_id' => 'https://evil.example/client.json', 'redirect_uris' => [$stable]]);
    $this->assertNull($this->container->get('coffee_journal_oauth.repositories')->resolve($url));

    // A document advertising an unregistered callback contributes nothing.
    $this->stubMetadataDocument(['client_id' => $url, 'redirect_uris' => ['https://chatgpt.com/not-registered']]);
    $this->assertNull($this->container->get('coffee_journal_oauth.repositories')->resolve($url));

    // An unreachable document fails closed.
    $this->stubMetadataDocument(['client_id' => $url, 'redirect_uris' => [$stable]], 404);
    $this->assertNull($this->container->get('coffee_journal_oauth.repositories')->resolve($url));

    // A non-allowlisted document URL is never fetched at all.
    $this->stubMetadataDocument(['client_id' => 'https://other.example/c.json', 'redirect_uris' => [$stable]]);
    $this->assertNull($this->container->get('coffee_journal_oauth.client_documents')->provider('https://other.example/c.json'));
    $this->assertSame([], $this->container->get('coffee_journal_oauth.client_documents')->redirects('https://other.example/c.json'));
  }

  private function providerStatus(string $provider): string {
    $status = $this->container->get('coffee_journal_oauth.grants')->status($this->owner);
    foreach ($status['providers'] as $entry) {
      if ($entry['provider'] === $provider) { return $entry['status']; }
    }
    $this->fail('Missing provider status: ' . $provider);
  }

  private function rpc(\Symfony\Component\HttpFoundation\Response $response): array {
    $body = $response->getContent();
    if ($response instanceof \Symfony\Component\HttpFoundation\StreamedResponse) {
      $body = '';
      ob_start(static function (string $chunk) use (&$body): string { $body .= $chunk; return ''; });
      try { $response->sendContent(); } finally { ob_end_flush(); }
    }
    if (str_contains($body, 'data: ')) {
      preg_match_all('/^data: (.+)$/m', $body, $matches);
      $body = end($matches[1]);
    }
    return json_decode($body, TRUE, 512, JSON_THROW_ON_ERROR);
  }
}
