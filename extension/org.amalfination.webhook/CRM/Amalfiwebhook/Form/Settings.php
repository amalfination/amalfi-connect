<?php

use Civi\AmalfiWebhook\Config;
use Civi\AmalfiWebhook\Entities;
use Civi\AmalfiWebhook\Settings;
use CRM_Amalfiwebhook_ExtensionUtil as E;

/**
 * Administer > System Settings > Amalfination Webhook.
 *
 * The secret field is always empty: the stored secret is never put back into the page. Leaving
 * it empty keeps the stored one; typing a new one replaces it.
 */
class CRM_Amalfiwebhook_Form_Settings extends CRM_Core_Form {

  public function buildQuickForm(): void {
    $this->setTitle(E::ts('Amalfination Webhook Settings'));

    $this->add('checkbox', 'enabled', E::ts('Send changes to the webhook'));
    $this->add('text', 'url', E::ts('Target URL'), ['class' => 'huge', 'placeholder' => 'https://']);
    // Added for its label and value only. The template writes the input itself with an empty
    // value: rendered by QuickForm, a submitted secret would be printed back into the page.
    $this->add('password', 'secret', E::ts('Shared secret'), ['class' => 'huge', 'autocomplete' => 'new-password']);

    $volunteer = Settings::civiVolunteerInstalled();
    $options = [];
    foreach (Entities::all() as $entity) {
      $label = $entity;
      if (in_array($entity, Entities::NEEDS_CIVIVOLUNTEER, TRUE) && !$volunteer) {
        $label .= ' ' . E::ts('(CiviVolunteer is not installed: not sent)');
      }
      $options[$label] = $entity;
    }
    $this->addCheckBox('entities', E::ts('Entities to send'), $options);

    $this->assign('secretState', Config::describeSecret(Settings::secret()));
    $this->assign('counts', (new \Civi\AmalfiWebhook\Outbox())->counts());
    $this->assign('nonProduction', Settings::nonProductionEnvironment());
    $this->assign('queueUrl', CRM_Utils_System::url('civicrm/admin/amalfiwebhook/queue', 'reset=1'));

    $this->addFormRule([self::class, 'formRule']);
    $this->addButtons([
      ['type' => 'submit', 'name' => E::ts('Save'), 'isDefault' => TRUE],
      ['type' => 'cancel', 'name' => E::ts('Cancel')],
    ]);
    parent::buildQuickForm();
  }

  public function setDefaultValues(): array {
    $settings = Civi::settings();
    $chosen = $settings->get(Settings::ENTITIES);
    if (!is_array($chosen)) {
      $chosen = Entities::DEFAULT_ON;
    }
    return [
      'enabled' => (bool) $settings->get(Settings::ENABLED),
      'url' => (string) $settings->get(Settings::URL),
      'entities' => array_fill_keys($chosen, 1),
    ];
  }

  public static function formRule($values): array {
    $errors = [];
    $url = trim((string) ($values['url'] ?? ''));
    if ($url !== '' || !empty($values['enabled'])) {
      $problem = Config::urlProblem($url);
      if ($problem) {
        $errors['url'] = $problem;
      }
    }
    $secret = (string) ($values['secret'] ?? '');
    if ($secret !== '') {
      $problem = Config::secretProblem($secret);
      if ($problem) {
        $errors['secret'] = $problem;
      }
    }
    elseif (!empty($values['enabled']) && Settings::secret() === '') {
      $errors['secret'] = E::ts('Enter the shared secret before switching sending on.');
    }
    return $errors;
  }

  public function postProcess(): void {
    $values = $this->exportValues();
    $settings = Civi::settings();
    $settings->set(Settings::ENABLED, !empty($values['enabled']));
    $settings->set(Settings::URL, trim((string) ($values['url'] ?? '')));
    $settings->set(Settings::ENTITIES, array_values(array_intersect(array_keys(array_filter((array) ($values['entities'] ?? []))), Entities::all())));
    if ((string) ($values['secret'] ?? '') !== '') {
      Settings::saveSecret((string) $values['secret']);
    }
    Settings::flush();
    CRM_Core_Session::setStatus(E::ts('Settings saved.'), E::ts('Amalfination Webhook'), 'success');
    // A fresh page: the form as rebuilt from this POST would carry the submitted values.
    CRM_Utils_System::redirect(CRM_Utils_System::url('civicrm/admin/amalfiwebhook', 'reset=1'));
  }

}
