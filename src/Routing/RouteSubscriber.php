<?php

namespace Drupal\cookieless_stats\Routing;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigCrudEvent;
use Drupal\Core\Config\ConfigEvents;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Routing\RouteBuilderInterface;
use Drupal\Core\Routing\RouteSubscriberBase;
use Drupal\Core\Routing\RoutingEvents;
use Drupal\Core\State\StateInterface;
use Symfony\Component\Routing\RouteCollection;

/**
 * Moves the beacon endpoint to the configured path.
 *
 * A changed path rebuilds the router, however the config was saved. Once the
 * rebuilt router serves the new path, pages that carry the old one are
 * invalidated, including any cached between the save and the rebuild.
 */
class RouteSubscriber extends RouteSubscriberBase {

  /**
   * The endpoint path used when none is configured.
   */
  public const DEFAULT_PATH = '/_c/e';

  /**
   * State key holding the endpoint path of the last router build.
   */
  public const STATE_KEY = 'cookieless_stats.endpoint_built';

  /**
   * Whether the router being built moves the endpoint.
   */
  protected bool $moved = FALSE;

  /**
   * Constructs a RouteSubscriber.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected StateInterface $state,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    protected RouteBuilderInterface $routeBuilder,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    $events = parent::getSubscribedEvents();
    $events[RoutingEvents::FINISHED][] = ['onRoutingFinished'];
    $events[ConfigEvents::SAVE][] = ['onConfigSave'];
    return $events;
  }

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    $route = $collection->get('cookieless_stats.hit');
    if ($route) {
      $path = (string) $this->configFactory->get('cookieless_stats.settings')->get('endpoint_path');
      $path = $path !== '' ? $path : self::DEFAULT_PATH;
      $route->setPath($path);
      $this->moved = $this->state->get(self::STATE_KEY) !== $path;
      if ($this->moved) {
        $this->state->set(self::STATE_KEY, $path);
      }
    }
  }

  /**
   * Invalidates pages carrying the old endpoint once the router has moved.
   */
  public function onRoutingFinished(): void {
    if ($this->moved) {
      $this->moved = FALSE;
      $this->cacheTagsInvalidator->invalidateTags(['config:cookieless_stats.settings']);
    }
  }

  /**
   * Marks the router for rebuild when the endpoint path changes.
   */
  public function onConfigSave(ConfigCrudEvent $event): void {
    if ($event->getConfig()->getName() === 'cookieless_stats.settings' && $event->isChanged('endpoint_path')) {
      $this->routeBuilder->setRebuildNeeded();
    }
  }

}
