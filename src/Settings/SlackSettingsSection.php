<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Settings;

use Nowo\FormKitBundle\Form\CsrfOnlyFormFactory;
use Nowo\InstanceSettingsBundle\Exception\InvalidSettingValueException;
use Nowo\InstanceSettingsBundle\Section\AbstractSettingsSection;
use Nowo\InstanceSettingsBundle\Section\SectionActionContext;
use Nowo\InstanceSettingsBundle\Section\SettingField;
use Nowo\InstanceSettingsBundle\Section\SettingsSectionActionsInterface;
use Nowo\InstanceSettingsBundle\Section\SettingsSectionNoticesInterface;
use Nowo\InstanceSettingsBundle\Section\SettingsSectionSaveFilterInterface;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Nowo\SlackKitBundle\Controller\TestConnectionController;
use Nowo\SlackKitBundle\Credentials\InstanceSettingsInstallationStore;
use Nowo\SlackKitBundle\Credentials\SlackInstallation;
use Nowo\SlackKitBundle\Credentials\SlackInstallationKey;
use Nowo\SlackKitBundle\Credentials\SlackInstallationStoreInterface;
use Nowo\SlackKitBundle\Id\SlackTeamId;
use Nowo\SlackKitBundle\NowoSlackKitBundle;
use Nowo\SlackKitBundle\Security\SlackSecret;
use Nowo\UiKitBundle\View\Action;
use Nowo\UiKitBundle\View\Label;
use SensitiveParameter;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_key_exists;
use function is_scalar;
use function trim;

/**
 * The Slack instance settings section (default name `slack`): bot token and signing secret (encrypted secrets),
 * workspace id and the e-mail lookup switch — the keys Symfony Beacon already uses — plus (1.8) the read-only workspace
 * name Test connection stores, and (1.13) the default app's credentials: `app_id`, `client_id` (plain) and
 * `client_secret` (encrypted secret, write-only, never revealable), resolved as a unit over the configuration by
 * {@see SlackAppConfigProviderInterface}. The intro shows the Interactivity
 * URL; *Test connection* (POST + CSRF) follows Save once a token is stored; notices say when Slack is not configured,
 * (1.13) where the app credentials come from (never their values), and add host notices.
 *
 * 1.13.1: a save that changes the app credentials must leave all three stored or none ({@see self::filterValues()});
 * a partial set is refused with an error on each missing field and nothing is saved.
 */
final class SlackSettingsSection extends AbstractSettingsSection implements SettingsSectionActionsInterface, SettingsSectionNoticesInterface, SettingsSectionSaveFilterInterface
{
    /** Translation key of the error shown on each missing app credentials field when a save would leave a partial set (1.13.1). */
    public const PARTIAL_APP_CREDENTIALS_ERROR = 'settings.slack.app_credentials_partial';

    /** English text of {@see self::PARTIAL_APP_CREDENTIALS_ERROR}, used without a translator. */
    private const PARTIAL_APP_CREDENTIALS_FALLBACK = 'Enter the Slack app id, client id and client secret together, or clear all three. Nothing was saved.';

    /** The default app's credentials fields, saved together or not at all (1.13.1). */
    private const APP_CREDENTIALS = [SlackAppConfigProvider::APP_ID, SlackAppConfigProvider::CLIENT_ID, SlackAppConfigProvider::CLIENT_SECRET];

    /**
     * @param string $name section name
     * @param SlackInstallationStoreInterface $store installation store (status and notices)
     * @param iterable<SlackSettingsNoticeProviderInterface> $noticeProviders host notices
     * @param UrlGeneratorInterface|null $urls router (Test connection, Interactivity URL)
     * @param CsrfOnlyFormFactory|null $csrfForms FormKit CSRF-only form factory
     * @param bool $testConnection whether the Test connection action is enabled
     * @param string|null $interactivityRoute route of the interactions endpoint (null: not mounted)
     * @param bool $hostStore the section is the default installation of a host store (`credentials.settings_section:
     *                        true`): an uninstall never clears it, so the notice says how to disconnect
     * @param string $defaultApp configured `default_app` (audit ZHG-L2: the installation this section shows)
     * @param SlackAppConfigProviderInterface|null $appConfig app credentials (1.13: the source notice; null: none)
     * @param InstanceSettingsInterface|null $settings Instance Settings holding this section (1.13.1: whether a client
     *                                                 secret is stored when a save leaves it blank; null: a blank secret counts as not stored)
     * @param TranslatorInterface|null $translator translator of the partial-set error (1.13.1; null: English)
     */
    public function __construct(
        private readonly string $name,
        private readonly SlackInstallationStoreInterface $store,
        private readonly iterable $noticeProviders = [],
        private readonly ?UrlGeneratorInterface $urls = null,
        private readonly ?CsrfOnlyFormFactory $csrfForms = null,
        private readonly bool $testConnection = true,
        private readonly ?string $interactivityRoute = null,
        private readonly bool $hostStore = false,
        private readonly string $defaultApp = SlackInstallationKey::DEFAULT_APP,
        private readonly ?SlackAppConfigProviderInterface $appConfig = null,
        private readonly ?InstanceSettingsInterface $settings = null,
        private readonly ?TranslatorInterface $translator = null,
    ) {
    }

    /**
     * 1.13.1: refuses a save that would leave the default app's credentials partly stored. When the save changes any of
     * `app_id`, `client_id` or `client_secret`, the three must end up all stored or all removed: a value left out of the
     * save (a blank secret in the form) keeps the stored one, a blank or null value removes it. Otherwise an
     * {@see InvalidSettingValueException} names each field that would be missing, and nothing is saved (Instance
     * Settings shows the message on those fields in the form; the API and import refuse the save).
     *
     * A save that does not change any of the three passes as is, so a partial set already stored before 1.13.1 does not
     * block other changes to the section; it stays "not configured" ({@see SlackAppConfigProvider}) and the default
     * installation's requests stay refused until it is completed or cleared. The stored secret is checked before the
     * save takes its lock: a concurrent save of the same fields can still leave a partial set, which is handled the
     * same way.
     *
     * @param array<string, mixed> $values field name => submitted value (may hold the client secret: never in a trace)
     * @param array<string, bool|float|int|string|null> $current effective plain values before the save
     *
     * @throws InvalidSettingValueException when the save would leave one or two of the three stored
     *
     * @return array<string, mixed> the values, unchanged
     */
    public function filterValues(#[SensitiveParameter] array $values, array $current): array
    {
        $changed = false;
        $stored  = [];
        foreach ([SlackAppConfigProvider::APP_ID, SlackAppConfigProvider::CLIENT_ID] as $name) {
            $before = self::filled($current[$name] ?? null);
            if (!array_key_exists($name, $values)) {
                $stored[$name] = $before !== null;

                continue;
            }
            $after         = self::filled($values[$name]);
            $changed       = $changed || $after !== $before;
            $stored[$name] = $after !== null;
        }
        if (array_key_exists(SlackAppConfigProvider::CLIENT_SECRET, $values)) {
            $changed                                       = true;
            $stored[SlackAppConfigProvider::CLIENT_SECRET] = self::filled($values[SlackAppConfigProvider::CLIENT_SECRET]) !== null;
        } else {
            $stored[SlackAppConfigProvider::CLIENT_SECRET] = $this->settings?->hasSecret($this->name . '.' . SlackAppConfigProvider::CLIENT_SECRET) ?? false;
        }
        $missing = [];
        foreach (self::APP_CREDENTIALS as $name) {
            if (!$stored[$name]) {
                $missing[] = $name;
            }
        }
        if (!$changed || $missing === [] || $missing === self::APP_CREDENTIALS) {
            return $values;
        }
        $message    = $this->translator?->trans(self::PARTIAL_APP_CREDENTIALS_ERROR, [], NowoSlackKitBundle::TRANSLATION_DOMAIN) ?? self::PARTIAL_APP_CREDENTIALS_FALLBACK;
        $violations = [];
        foreach ($missing as $name) {
            $violations[$name] = [$message];
        }

        throw new InvalidSettingValueException($this->name, $violations);
    }

    /**
     * Section name.
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Title key.
     */
    public function getLabel(): string
    {
        return 'settings.slack.label';
    }

    /**
     * `NowoSlackKitBundle`.
     */
    public function getTranslationDomain(): string
    {
        return NowoSlackKitBundle::TRANSLATION_DOMAIN;
    }

    /**
     * Intro with the Interactivity URL to paste in the Slack app.
     */
    public function getIntro(): TranslatableMessage
    {
        $url = '-';
        if ($this->urls instanceof UrlGeneratorInterface && $this->interactivityRoute !== null) {
            $url = $this->urls->generate($this->interactivityRoute, [], UrlGeneratorInterface::ABSOLUTE_URL);
        }

        return new TranslatableMessage('settings.slack.intro', ['%url%' => $url], NowoSlackKitBundle::TRANSLATION_DOMAIN);
    }

    /**
     * UiKit icon.
     */
    public function getIcon(): string
    {
        return 'tabler:brand-slack';
    }

    /**
     * Fields in form order.
     *
     * @return iterable<SettingField>
     */
    public function getFields(): iterable
    {
        yield SettingField::secret('bot_token', 'settings.slack.bot_token', 'settings.slack.bot_token_help', constraints: [
            new Regex(pattern: SlackSecret::BOT_TOKEN_PATTERN, message: 'A bot token starts with xoxb- (user, app-level and refresh tokens are refused).'),
        ]);
        yield SettingField::secret('signing_secret', 'settings.slack.signing_secret', 'settings.slack.signing_secret_help', constraints: [
            new Length(min: 16, max: 128),
            new Regex(pattern: SlackSecret::SIGNING_SECRET_PATTERN, message: 'A signing secret has 16 to 128 letters or digits.'),
        ]);
        yield SettingField::string('team_id', null, 'settings.slack.team_id', 'settings.slack.team_id_help', constraints: [
            new Regex(pattern: SlackTeamId::PATTERN, message: 'A workspace id starts with T (or E) followed by capital letters and digits.'),
        ]);
        yield SettingField::bool('allow_email_lookup', false, 'settings.slack.allow_email_lookup', 'settings.slack.allow_email_lookup_help');
        yield SettingField::string(InstanceSettingsInstallationStore::TEAM_NAME, null, 'settings.slack.team_name', 'settings.slack.team_name_help', constraints: [
            new Length(max: InstanceSettingsInstallationStore::TEAM_NAME_MAX_LENGTH),
        ])->withFormOptions(['disabled' => true]);
        // 1.13: the default app's credentials ("Add to Slack", the api_app_id check, host OAuth flows). All three or
        // none: a partial set is "not configured" and is never completed from the configuration.
        yield SettingField::string(SlackAppConfigProvider::APP_ID, null, 'settings.slack.app_id', 'settings.slack.app_id_help', constraints: [
            new Regex(pattern: SlackAppConfigProvider::APP_ID_PATTERN, message: 'A Slack app id starts with A followed by capital letters and digits.'),
        ]);
        yield SettingField::string(SlackAppConfigProvider::CLIENT_ID, null, 'settings.slack.client_id', 'settings.slack.client_id_help', constraints: [
            new Regex(pattern: SlackAppConfigProvider::CLIENT_ID_PATTERN, message: 'A Slack client id is two groups of digits separated by a dot.'),
        ]);
        // Write-only: never revealable, never echoed back in the form.
        yield SettingField::secret(SlackAppConfigProvider::CLIENT_SECRET, 'settings.slack.client_secret', 'settings.slack.client_secret_help', constraints: [
            new Length(min: 16, max: 128),
            new Regex(pattern: SlackSecret::CLIENT_SECRET_PATTERN, message: 'A client secret has 16 to 128 letters or digits.'),
        ]);
    }

    /**
     * *Test connection* once a token is stored.
     *
     * @param SectionActionContext $context page being rendered (unused: the page itself is access-checked)
     *
     * @return iterable<Action>
     */
    public function getActions(SectionActionContext $context): iterable
    {
        if (!$this->testConnection || !$this->urls instanceof UrlGeneratorInterface || !$this->csrfForms instanceof CsrfOnlyFormFactory || !$this->store->find(new SlackInstallationKey($this->defaultApp)) instanceof SlackInstallation) {
            return [];
        }
        $url = $this->urls->generate(TestConnectionController::ROUTE);

        return [new Action(
            'custom',
            new Label('settings.slack.test_connection', NowoSlackKitBundle::TRANSLATION_DOMAIN),
            $url,
            method: 'POST',
            variant: 'secondary',
            attributes: ['data-testid' => 'slack-kit-test-connection'],
            form: $this->csrfForms->createNamed($url, TestConnectionController::CSRF_TOKEN_ID)->createView(),
        )];
    }

    /**
     * "Not configured" / "workspace id missing" (with a host store: "an uninstall keeps these credentials") plus the
     * host notices.
     *
     * @param SectionActionContext $context page being rendered (unused)
     *
     * @return iterable<TranslatableMessage>
     */
    public function getNotices(SectionActionContext $context): iterable
    {
        $installation = $this->store->find(new SlackInstallationKey($this->defaultApp));
        if (!$installation instanceof SlackInstallation || !$this->store->findSigningSecret($this->defaultApp) instanceof SlackSecret) {
            yield new TranslatableMessage('settings.slack.notice_off', [], NowoSlackKitBundle::TRANSLATION_DOMAIN);
        } elseif (!$installation->teamId instanceof SlackTeamId) {
            yield new TranslatableMessage('settings.slack.notice_no_team', [], NowoSlackKitBundle::TRANSLATION_DOMAIN);
        }
        if ($this->hostStore && $installation instanceof SlackInstallation) {
            yield new TranslatableMessage('settings.slack.notice_host_store', [], NowoSlackKitBundle::TRANSLATION_DOMAIN);
        }
        if ($this->appConfig instanceof SlackAppConfigProviderInterface) {
            yield new TranslatableMessage($this->appSourceNotice($this->appConfig->current()), [], NowoSlackKitBundle::TRANSLATION_DOMAIN);
        }
        foreach ($this->noticeProviders as $provider) {
            yield from $provider->getNotices();
        }
    }

    /**
     * A submitted or stored value as a non-empty trimmed string, or null (nothing stored).
     */
    private static function filled(#[SensitiveParameter] mixed $value): ?string
    {
        if ($value === null || $value === false || !is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * 1.13: where the app credentials come from (db / env / none, incomplete or unreadable), never their values.
     */
    private function appSourceNotice(SlackAppConfig $config): string
    {
        return match (true) {
            $config->incomplete && $config->source === SlackAppConfig::SOURCE_DB => 'settings.slack.notice_app_source_incomplete',
            $config->incomplete                                                  => 'settings.slack.notice_app_source_unreadable',
            $config->source === SlackAppConfig::SOURCE_DB                        => 'settings.slack.notice_app_source_db',
            $config->source === SlackAppConfig::SOURCE_ENV                       => 'settings.slack.notice_app_source_env',
            default                                                              => 'settings.slack.notice_app_source_none',
        };
    }
}
