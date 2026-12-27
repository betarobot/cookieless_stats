<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\cookieless_stats\PageContext;
use Drupal\Core\Path\PathMatcherInterface;
use Drupal\Core\Routing\RouteMatch;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\node\Traits\NodeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Route;

/**
 * Tests page context resolution, signing and attachments.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class PageContextTest extends KernelTestBase {

  use NodeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'cookieless_stats', 'cookieless_stats_test', 'node', 'taxonomy', 'user', 'system', 'field', 'text', 'filter', 'path_alias',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['cookieless_stats']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
  }

  /**
   * Builds a PageContext for a route with the given parameters.
   */
  protected function context(string $name, array $defaults = [], array $params = [], bool $front = FALSE, array $options = []): PageContext {
    $matcher = $this->createStub(PathMatcherInterface::class);
    $matcher->method('isFrontPage')->willReturn($front);
    $path = '/' . $name . implode('', array_map(fn($key) => '/{' . $key . '}', array_keys($params)));
    $route_match = new RouteMatch($name, new Route($path, $defaults, [], $options), $params);
    return new PageContext($route_match, $matcher, $this->container->get('private_key'), $this->container->get('module_handler'));
  }

  /**
   * Tests a node route.
   */
  public function testNode(): void {
    $node = $this->createNode(['type' => 'article', 'nid' => 5]);
    $ctx = $this->context('entity.node.canonical', [], ['node' => $node])->build();
    $this->assertSame(['t' => 'node', 'k' => '5', 'b' => 'article', 'f' => 0], $ctx);
  }

  /**
   * Tests a Views page display route, regardless of pager.
   */
  public function testView(): void {
    $ctx = $this->context('view.test_page_display.page_1', ['view_id' => 'test_page_display', 'display_id' => 'page_1'])->build();
    $this->assertSame(['t' => 'view', 'k' => 'test_page_display:page_1', 'b' => 'test_page_display', 'f' => 0], $ctx);
  }

  /**
   * Tests a term route.
   */
  public function testTerm(): void {
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    $term = Term::create(['vid' => 'tags', 'name' => 'x']);
    $term->save();
    $ctx = $this->context('entity.taxonomy_term.canonical', [], ['taxonomy_term' => $term])->build();
    $this->assertSame(['t' => 'term', 'k' => (string) $term->id(), 'b' => 'tags', 'f' => 0], $ctx);
  }

  /**
   * Tests that a term page served by a view is still recorded as its term.
   */
  public function testTermServedByView(): void {
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    $term = Term::create(['vid' => 'tags', 'name' => 'x']);
    $term->save();
    $defaults = ['view_id' => 'taxonomy_term', 'display_id' => 'page_1'];
    $ctx = $this->context('entity.taxonomy_term.canonical', $defaults, ['taxonomy_term' => $term])->build();
    $this->assertSame(['t' => 'term', 'k' => (string) $term->id(), 'b' => 'tags', 'f' => 0], $ctx);
  }

  /**
   * Tests that a view page with arguments keeps the plain view key.
   */
  public function testViewArgumentsIgnored(): void {
    $defaults = ['view_id' => 'related', 'display_id' => 'page_1'];
    $options = ['_view_argument_map' => ['arg_0' => 'arg_0']];
    $ctx = $this->context('view.related.page_1', $defaults, ['arg_0' => '7'], FALSE, $options)->build();
    $this->assertSame(['t' => 'view', 'k' => 'related:page_1', 'b' => 'related', 'f' => 0], $ctx);
  }

  /**
   * Tests that other modules may alter the context within the limits.
   */
  public function testAlter(): void {
    $state = $this->container->get('state');
    $state->set('cookieless_stats_test.context', ['t' => 'forum', 'k' => '12', 'b' => 'forums']);
    $page = $this->context('forum.page', [], [], TRUE);
    $ctx = $page->build();
    $this->assertSame(['t' => 'forum', 'k' => '12', 'b' => 'forums', 'f' => 1], $ctx);
    // A custom type passes the endpoint's checks.
    $this->assertSame($ctx, $page->decode($page->encode($ctx)));

    // A context the endpoint would refuse is ignored.
    $invalid = [
      ['t' => 'Bad-Type'],
      ['t' => str_repeat('a', 17)],
      ['k' => str_repeat('a', 129)],
      ['b' => str_repeat('a', 65)],
      ['k' => 12],
    ];
    foreach ($invalid as $override) {
      $state->set('cookieless_stats_test.context', $override);
      $this->assertSame(['t' => 'route', 'k' => 'forum.page', 'b' => 'forum', 'f' => 0], $this->context('forum.page')->build(), json_encode($override));
    }
  }

  /**
   * Tests generic routes, entity routes, and the front page flag.
   */
  public function testRouteAndFront(): void {
    $this->assertSame(
      ['t' => 'route', 'k' => 'user.login', 'b' => 'user', 'f' => 0],
      $this->context('user.login')->build()
    );
    $this->assertSame(
      ['t' => 'route', 'k' => 'entity.user.canonical', 'b' => 'user', 'f' => 0],
      $this->context('entity.user.canonical')->build()
    );
    $this->assertSame('', PageContext::routeModule('plain'));
    $this->assertSame(1, $this->context('user.login', [], [], TRUE)->build()['f']);
  }

  /**
   * Tests signing, verification and decoding.
   */
  public function testSigning(): void {
    $page = $this->context('user.login');
    $json = $page->encode(['t' => 'route', 'k' => 'user.login', 'b' => '', 'f' => 0]);
    $this->assertSame('{"t":"route","k":"user.login","b":"","f":0}', $json);
    $sig = $page->sign($json);
    $this->assertTrue($page->verify($json, $sig));
    $this->assertFalse($page->verify(str_replace('login', 'logout', $json), $sig));
    $this->assertSame(['t' => 'route', 'k' => 'user.login', 'b' => '', 'f' => 0], $page->decode($json));
    $this->assertNull($page->decode('{"t":"evil"}'));
    $this->assertNull($page->decode('not json'));
    $this->assertNull($page->decode('{"t":"node","k":"' . str_repeat('a', 129) . '","b":"","f":0}'));
    $this->assertNull($page->decode('{"t":"node","k":"1","b":"","f":2}'));
  }

  /**
   * Tests attachments on admin and public routes.
   */
  public function testAttachments(): void {
    $service = $this->container->get('cookieless_stats.page_attachments');
    $this->setCurrentRoute('system.admin', '/admin', TRUE);
    $attachments = [];
    $service->attach($attachments);
    $this->assertArrayNotHasKey('#attached', $attachments);

    $this->setCurrentRoute('user.login', '/some-page');
    $attachments = [];
    $service->attach($attachments);
    $this->assertContains('cookieless_stats/beacon', $attachments['#attached']['library']);
    $settings = $attachments['#attached']['drupalSettings']['cookielessStats'];
    $this->assertSame('/_c/e', $settings['endpoint']);
    $this->assertSame('/dl/', $settings['dlr']);
    $this->assertSame('reduce', $settings['ps']);
    $this->assertContains('zip', $settings['dl']);
    $this->assertTrue($this->container->get('cookieless_stats.page_context')->verify($settings['ctx'], $settings['sig']));
    foreach (['route', 'user.roles', 'url.path'] as $context) {
      $this->assertContains($context, $attachments['#cache']['contexts']);
    }
    $this->assertContains('config:cookieless_stats.settings', $attachments['#cache']['tags']);

    // An excluded path is skipped.
    $this->setCurrentRoute('user.login', '/user/login');
    $attachments = [];
    $service->attach($attachments);
    $this->assertArrayNotHasKey('#attached', $attachments);
  }

  /**
   * Tests that an excluded path alias suppresses the beacon.
   */
  public function testExcludedAlias(): void {
    $node = $this->createNode(['type' => 'article']);
    PathAlias::create(['path' => '/node/' . $node->id(), 'alias' => '/secret', 'langcode' => 'und'])->save();
    $this->config('cookieless_stats.settings')->set('excluded_paths', '/secret')->save();
    // The alias prefix list is built from the router.
    $this->container->get('router.builder')->rebuild();
    $this->container->get('path_alias.prefix_list')->clear();
    $this->setCurrentRoute('user.login', '/node/' . $node->id());
    $attachments = [];
    $this->container->get('cookieless_stats.page_attachments')->attach($attachments);
    $this->assertArrayNotHasKey('#attached', $attachments);
  }

  /**
   * Tests that excluded roles get no beacon.
   */
  public function testExcludedRole(): void {
    $this->setUpCurrentUser([], [], FALSE);
    $this->config('cookieless_stats.settings')->set('excluded_roles', ['authenticated'])->save();
    $this->setCurrentRoute('user.login', '/some-page');
    $attachments = [];
    $this->container->get('cookieless_stats.page_attachments')->attach($attachments);
    $this->assertArrayNotHasKey('#attached', $attachments);
  }

  /**
   * Tests that error pages and HttpException subrequests get no beacon.
   */
  public function testErrorPagesExcluded(): void {
    $service = $this->container->get('cookieless_stats.page_attachments');
    foreach (['system.401', 'system.403', 'system.404', 'system.4xx'] as $route) {
      $this->setCurrentRoute($route, '/missing');
      $attachments = [];
      $service->attach($attachments);
      $this->assertArrayNotHasKey('#attached', $attachments);
    }

    // Custom 404/403 node page with an exception attribute on the subrequest.
    $this->setCurrentRoute('entity.node.canonical', '/missing');
    $this->container->get('request_stack')->getCurrentRequest()->attributes->set('exception', new NotFoundHttpException());
    $attachments = [];
    $service->attach($attachments);
    $this->assertArrayNotHasKey('#attached', $attachments);
  }

  /**
   * Points the current route and path at the given values.
   */
  protected function setCurrentRoute(string $name, string $path, bool $admin = FALSE): void {
    $request = Request::create($path);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $request->attributes->set('_route', $name);
    $request->attributes->set('_route_object', new Route($path, [], [], $admin ? ['_admin_route' => TRUE] : []));
    $this->container->get('request_stack')->push($request);
    $this->container->get('path.current')->setPath($path, $request);
  }

}
