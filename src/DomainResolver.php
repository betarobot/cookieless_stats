<?php

namespace Drupal\cookieless_stats;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Symfony\Component\HttpFoundation\Request;

/**
 * Resolves the canonical domain key and label for multi-domain setups.
 *
 * Works generically from the HTTP host on any multi-domain Drupal site. When
 * the Domain Access module is installed, active domain negotiation (including
 * domain aliases) and configured domain labels are used automatically. Other
 * modules can customize domain mapping via hook_cookieless_stats_domain_alter().
 */
class DomainResolver {

  use StringTranslationTrait;

  /**
   * Cached map of normalized hostname => human label from Domain Access.
   *
   * @var string[]|null
   */
  protected ?array $configured = NULL;

  /**
   * Constructs a DomainResolver.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param object|null $domainNegotiator
   *   Optional Domain Access negotiator service (@?domain.negotiator).
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ModuleHandlerInterface $moduleHandler,
    protected ?object $domainNegotiator = NULL,
  ) {}

  /**
   * Resolves the canonical host key for a request.
   */
  public function resolve(Request $request): string {
    $host = self::normalizeHost($request->getHost());
    if ($this->domainNegotiator !== NULL && method_exists($this->domainNegotiator, 'getActiveDomain')) {
      try {
        $active = $this->domainNegotiator->getActiveDomain(TRUE);
        if (is_object($active) && method_exists($active, 'getHostname')) {
          $canonical = self::normalizeHost((string) $active->getHostname());
          if ($canonical !== '') {
            $host = $canonical;
          }
        }
      }
      catch (\Throwable) {
        // Fall back to the request host if domain negotiation fails.
      }
    }
    $this->moduleHandler->alter('cookieless_stats_domain', $host, $request);
    return is_string($host) ? self::normalizeHost($host) : '';
  }

  /**
   * Returns the display label for a stored domain key.
   */
  public function label(string $host): string {
    if ($host === '') {
      return (string) $this->t('Default');
    }
    $configured = $this->configuredDomains();
    return $configured[$host] ?? $host;
  }

  /**
   * Returns configured domains from Domain Access, keyed by normalized host.
   *
   * @return string[]
   *   Map of normalized host => human-readable label, or [] when Domain Access
   *   is not installed.
   */
  public function configuredDomains(): array {
    if ($this->configured !== NULL) {
      return $this->configured;
    }
    $this->configured = [];
    if (!$this->entityTypeManager->hasDefinition('domain')) {
      return $this->configured;
    }
    try {
      $domains = $this->entityTypeManager->getStorage('domain')->loadMultiple();
      uasort($domains, static function ($a, $b): int {
        $wa = method_exists($a, 'getWeight') ? (int) $a->getWeight() : 0;
        $wb = method_exists($b, 'getWeight') ? (int) $b->getWeight() : 0;
        return [$wa, (string) $a->label()] <=> [$wb, (string) $b->label()];
      });
      foreach ($domains as $domain) {
        if (!method_exists($domain, 'getHostname')) {
          continue;
        }
        $host = self::normalizeHost((string) $domain->getHostname());
        if ($host !== '' && !isset($this->configured[$host])) {
          $this->configured[$host] = (string) $domain->label();
        }
      }
    }
    catch (\Throwable) {
      $this->configured = [];
    }
    return $this->configured;
  }

  /**
   * Normalizes a hostname: lowercase, no port, no control chars, no www.
   */
  public static function normalizeHost(string $host): string {
    $host = trim($host);
    if ($host === '' || !mb_check_encoding($host, 'UTF-8')) {
      return '';
    }
    // Strip port suffix (e.g. example.com:8080) without touching IPv6 literals.
    if (!str_starts_with($host, '[') && str_contains($host, ':')) {
      $host = explode(':', $host, 2)[0];
    }
    $host = preg_replace('/[\x00-\x20\x7F]+/', '', $host);
    $host = mb_strtolower($host);
    if (str_starts_with($host, 'www.')) {
      $host = substr($host, 4);
    }
    return mb_substr($host, 0, 128);
  }

}
