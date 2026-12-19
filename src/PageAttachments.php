<?php

namespace Drupal\cookieless_stats;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Path\CurrentPathStack;
use Drupal\Core\Path\PathMatcherInterface;
use Drupal\path_alias\AliasManagerInterface;
use Drupal\Core\Routing\AdminContext;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Attaches the tracking beacon to public pages.
 */
class PageAttachments {

  /**
   * Constructs a PageAttachments.
   */
  public function __construct(
    protected PageContext $pageContext,
    protected ConfigFactoryInterface $configFactory,
    protected AdminContext $adminContext,
    protected AccountInterface $currentUser,
    protected PathMatcherInterface $pathMatcher,
    protected CurrentPathStack $currentPath,
    protected ?AliasManagerInterface $aliasManager = NULL,
    protected ?RequestStack $requestStack = NULL,
  ) {}

  /**
   * Implements hook_page_attachments().
   */
  public function attach(array &$attachments): void {
    $config = $this->configFactory->get('cookieless_stats.settings');
    $attachments['#cache']['contexts'][] = 'route';
    $attachments['#cache']['contexts'][] = 'user.roles';
    $attachments['#cache']['contexts'][] = 'url.path';
    $attachments['#cache']['tags'][] = 'config:cookieless_stats.settings';

    if ($this->adminContext->isAdminRoute() || $this->isErrorPage()) {
      return;
    }
    $excluded_paths = (string) $config->get('excluded_paths');
    if ($excluded_paths !== '') {
      $path = $this->currentPath->getPath();
      if ($this->pathMatcher->matchPath($path, $excluded_paths)) {
        return;
      }
      if ($this->aliasManager && $this->pathMatcher->matchPath($this->aliasManager->getAliasByPath($path), $excluded_paths)) {
        return;
      }
    }
    if (array_intersect($this->currentUser->getRoles(), (array) $config->get('excluded_roles'))) {
      return;
    }

    $json = $this->pageContext->encode($this->pageContext->build());
    $attachments['#attached']['library'][] = 'cookieless_stats/beacon';
    $attachments['#attached']['drupalSettings']['cookielessStats'] = [
      'endpoint' => Url::fromRoute('cookieless_stats.hit')->toString(),
      'ctx' => $json,
      'sig' => $this->pageContext->sign($json),
      'ps' => (string) $config->get('privacy_signals'),
      'eng' => (bool) $config->get('require_engagement'),
      'dl' => array_values((array) $config->get('download_extensions')),
      'dlr' => Url::fromRoute('cookieless_stats.download')->toString() . '/',
    ];
  }

  /**
   * Checks whether the current request is an HTTP error page (such as 403/404).
   */
  protected function isErrorPage(): bool {
    $request = $this->requestStack?->getCurrentRequest();
    if (!$request) {
      return FALSE;
    }
    if ($request->attributes->get('exception') instanceof HttpExceptionInterface) {
      return TRUE;
    }
    $route_name = (string) $request->attributes->get('_route', '');
    return in_array($route_name, ['system.401', 'system.403', 'system.404'], TRUE);
  }

}
