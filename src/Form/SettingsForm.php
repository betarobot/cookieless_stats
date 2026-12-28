<?php

namespace Drupal\cookieless_stats\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Path\PathValidatorInterface;
use Drupal\Core\Url;
use Drupal\user\RoleInterface;

/**
 * Settings form for Cookieless Stats.
 */
class SettingsForm extends ConfigFormBase {

  use AutowireTrait;

  /**
   * Constructs a SettingsForm.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param \Drupal\Core\Config\TypedConfigManagerInterface $typed_config_manager
   *   The typed config manager.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Path\PathValidatorInterface $pathValidator
   *   The path validator.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected PathValidatorInterface $pathValidator,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'cookieless_stats_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['cookieless_stats.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('cookieless_stats.settings');

    $form['stored'] = [
      '#type' => 'details',
      '#title' => $this->t('What is stored'),
      '#open' => TRUE,
      'text' => [
        '#markup' => '<p>' . $this->t('No cookies are set and no IP address or full user agent is stored. Visitors are told apart by a hash that mixes the request details with a salt that changes every day, so a person cannot be followed from one day to the next. For each page view only the path, the referrer host (never the full referrer URL) and coarse device and browser classes are kept, and for a download click only the file address without its query string. Raw rows are kept for the number of days set below; after that only daily totals remain.') . '</p>',
      ],
    ];

    $roles = [];
    foreach ($this->entityTypeManager->getStorage('user_role')->loadMultiple() as $id => $role) {
      if ($id !== RoleInterface::ANONYMOUS_ID) {
        $roles[$id] = $role->label();
      }
    }
    $form['excluded_roles'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Excluded roles'),
      '#description' => $this->t('Visits by users with these roles are not tracked.'),
      '#options' => $roles,
      '#default_value' => $config->get('excluded_roles') ?? [],
    ];
    $form['excluded_paths'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Excluded paths'),
      '#description' => $this->t('One path per line. The * character is a wildcard, for example /admin/*.'),
      '#default_value' => $config->get('excluded_paths'),
      '#rows' => 4,
    ];
    $form['privacy_signals'] = [
      '#type' => 'radios',
      '#title' => $this->t('Global Privacy Control and Do Not Track'),
      '#options' => [
        'reduce' => $this->t('Reduce: count the page view and download, without a visitor identifier'),
        'exclude' => $this->t('Exclude: record no page view or download'),
        'ignore' => $this->t('Ignore: count like any other visitor'),
      ],
      '#description' => $this->t('Reduced page views count toward page views per page and per hour, but not toward visitors, visits, landing and exit pages, referrers, devices or browsers.'),
      '#default_value' => $config->get('privacy_signals'),
    ];
    $form['require_engagement'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Count a page view only after the visitor engages'),
      '#description' => $this->t('Waits for a scroll, click, tap or key press, or for the page to be visible for 2 seconds. Filters bots that load pages without acting on them, but visitors who leave within 2 seconds without interacting are no longer counted, so numbers drop.'),
      '#default_value' => (bool) $config->get('require_engagement'),
    ];
    $form['bot_patterns'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Bot patterns'),
      '#description' => $this->t('One case-insensitive User-Agent fragment per line. Matching requests are ignored.'),
      '#default_value' => implode("\n", $config->get('bot_patterns') ?? []),
      '#rows' => 8,
    ];
    $form['download_extensions'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Download file extensions'),
      '#description' => $this->t('Clicks on links to files with these extensions are counted as downloads, separated by spaces or commas, for example pdf zip dmg. Leave empty to count no downloads.'),
      '#default_value' => implode(' ', $config->get('download_extensions') ?? []),
      '#maxlength' => 512,
    ];
    $form['endpoint_path'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Endpoint path'),
      '#description' => $this->t('The path page views are sent to. Ad blockers block paths that look like analytics, so avoid words such as stats, track, hit, collect, beacon or pixel. Lowercase letters, digits, - and _ only, for example /_c/e.'),
      '#default_value' => $config->get('endpoint_path'),
      '#maxlength' => 64,
      '#required' => TRUE,
    ];
    $form['visit_timeout'] = [
      '#type' => 'number',
      '#title' => $this->t('Visit timeout (minutes)'),
      '#description' => $this->t('Inactivity after which a new visit starts.'),
      '#min' => 5,
      '#max' => 240,
      '#default_value' => $config->get('visit_timeout'),
      '#required' => TRUE,
    ];
    $form['raw_retention_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Raw data retention (days)'),
      '#description' => $this->t('Raw hits and visits are deleted after this many days.'),
      '#min' => 1,
      '#max' => 30,
      '#default_value' => $config->get('raw_retention_days'),
      '#required' => TRUE,
    ];
    $form['aggregate_retention_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Daily totals retention (days)'),
      '#description' => $this->t('0 keeps daily totals forever.'),
      '#min' => 0,
      '#max' => 3650,
      '#default_value' => $config->get('aggregate_retention_days'),
      '#required' => TRUE,
    ];
    $form['flood_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Flood limit (hits)'),
      '#description' => $this->t('Maximum hits accepted per client within the flood window.'),
      '#min' => 1,
      '#default_value' => $config->get('flood_limit'),
      '#required' => TRUE,
    ];
    $form['flood_window'] = [
      '#type' => 'number',
      '#title' => $this->t('Flood window (seconds)'),
      '#min' => 60,
      '#default_value' => $config->get('flood_window'),
      '#required' => TRUE,
    ];

    $form = parent::buildForm($form, $form_state);
    $form['actions']['purge'] = [
      '#type' => 'link',
      '#title' => $this->t('Purge all data'),
      '#url' => Url::fromRoute('cookieless_stats.purge'),
      '#attributes' => ['class' => ['button', 'button--danger']],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    foreach ($this->parseExtensions((string) $form_state->getValue('download_extensions')) as $extension) {
      if (!preg_match('/^[a-z0-9]{1,16}$/', $extension)) {
        $form_state->setErrorByName('download_extensions', $this->t('"@extension" is not a file extension. Use letters and digits only, without the dot.', ['@extension' => $extension]));
        break;
      }
    }
    $endpoint = (string) $form_state->getValue('endpoint_path');
    if (!preg_match('#^(/[a-z0-9_\-]+)+$#D', $endpoint) || preg_match('#^/(admin|user)(/|$)#', $endpoint)) {
      $form_state->setErrorByName('endpoint_path', $this->t('The endpoint path must start with /, use lowercase letters, digits, - and _ only, not end with / and not be under /admin or /user.'));
    }
    elseif (($url = $this->pathValidator->getUrlIfValidWithoutAccessCheck($endpoint)) && (!$url->isRouted() || $url->getRouteName() !== 'cookieless_stats.hit')) {
      $form_state->setErrorByName('endpoint_path', $this->t('The path %path is already in use.', ['%path' => $endpoint]));
    }
    $raw = (int) $form_state->getValue('raw_retention_days');
    $aggregate = (int) $form_state->getValue('aggregate_retention_days');
    if ($aggregate !== 0 && $aggregate <= $raw) {
      $form_state->setErrorByName('aggregate_retention_days', $this->t('Daily totals retention must be 0 or longer than the raw data retention.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $endpoint = (string) $form_state->getValue('endpoint_path');
    $patterns = array_values(array_filter(
      array_map('trim', preg_split('/\R/', (string) $form_state->getValue('bot_patterns'))),
      static fn(string $pattern): bool => $pattern !== ''
    ));
    $this->config('cookieless_stats.settings')
      ->set('excluded_roles', array_values(array_filter($form_state->getValue('excluded_roles'))))
      ->set('excluded_paths', trim((string) $form_state->getValue('excluded_paths')))
      ->set('privacy_signals', (string) $form_state->getValue('privacy_signals'))
      ->set('require_engagement', (bool) $form_state->getValue('require_engagement'))
      ->set('bot_patterns', $patterns)
      ->set('download_extensions', $this->parseExtensions((string) $form_state->getValue('download_extensions')))
      ->set('endpoint_path', $endpoint)
      ->set('visit_timeout', (int) $form_state->getValue('visit_timeout'))
      ->set('raw_retention_days', (int) $form_state->getValue('raw_retention_days'))
      ->set('aggregate_retention_days', (int) $form_state->getValue('aggregate_retention_days'))
      ->set('flood_limit', (int) $form_state->getValue('flood_limit'))
      ->set('flood_window', (int) $form_state->getValue('flood_window'))
      ->save();
    parent::submitForm($form, $form_state);
  }

  /**
   * Splits the extensions field into unique lowercase extensions.
   *
   * @return string[]
   *   The extensions, without leading dots.
   */
  protected function parseExtensions(string $value): array {
    $extensions = preg_split('/[\s,]+/', mb_strtolower($value), -1, PREG_SPLIT_NO_EMPTY);
    return array_values(array_unique(array_map(fn(string $e) => ltrim($e, '.'), $extensions)));
  }

}
