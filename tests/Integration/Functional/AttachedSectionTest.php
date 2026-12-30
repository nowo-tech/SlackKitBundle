<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Integration\Functional;

use Doctrine\Persistence\ManagerRegistry;
use Nowo\InstanceSettingsBundle\Entity\SettingValue;
use Nowo\InstanceSettingsBundle\Exception\InvalidSettingValueException;
use Nowo\InstanceSettingsBundle\Section\SettingsSectionEnvLocksInterface;
use Nowo\SlackKitBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\SlackKitBundle\Tests\Integration\Kernel\SlackKitTestKernel;
use Nowo\SlackKitBundle\Tests\Support\SlackAppModeEnvLoader;
use Nowo\SlackKitBundle\Tests\Support\SlackImportSettingsSection;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;

/**
 * A host application's own field on the Slack settings page through InstanceSettings `attached_sections`
 * (docs/USAGE.md, "Your own fields on the Slack settings page"). SlackKit has no code for it: the test protects the
 * documented recipe. `admin` may open the Slack section but not the attached one; `owner` may open both.
 */
final class AttachedSectionTest extends KernelTestCase
{
    private const PAGE     = '/admin/settings/sections/slack';
    private const FIELDSET = 'fieldset[data-nowo-instance-settings-attached="slack_import"]';

    protected function setUp(): void
    {
        parent::setUp();
        if (!interface_exists(SettingsSectionEnvLocksInterface::class)) {
            self::markTestSkipped('Attached sections and env-locked fields need nowo-tech/instance-settings-bundle >= 1.28; an older version is installed.');
        }
    }

    public function testTheHostFieldIsShownOnTheSlackPageAndSavedUnderItsOwnKey(): void
    {
        $kernel = $this->bootHost();
        $client = $this->client($kernel, 'owner');

        $crawler = $client->request('GET', self::PAGE);
        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter(self::FIELDSET . ' select[name$="[app_mode]"]'));

        $form = $this->sectionForm($crawler);
        $this->fill($form, $crawler, 'app_mode', 'distributed');
        $this->fill($form, $crawler, 'team_id', 'T0000000001');
        $client->submit($form);

        self::assertTrue($client->getResponse()->isRedirect(self::PAGE));
        self::assertSame('distributed', $this->settings($kernel)->getString('slack_import.app_mode'));
        self::assertSame('T0000000001', $this->settings($kernel)->getString('slack.team_id'));
        $keys = $this->storedKeys($kernel);
        self::assertContains('slack_import.app_mode', $keys);
        self::assertContains('slack.team_id', $keys);
        self::assertNotContains('slack.app_mode', $keys);
    }

    public function testAUserWithoutTheSectionPermissionNeitherSeesNorSavesTheField(): void
    {
        $kernel = $this->bootHost();

        // The field name and its snapshot token, as a permitted user's page renders them.
        $owner   = $this->client($kernel, 'owner');
        $crawler = $owner->request('GET', self::PAGE);
        $form    = $this->sectionForm($crawler);
        $this->fill($form, $crawler, 'app_mode', 'distributed');
        $forged = $form->getPhpValues();

        $admin   = $this->client($kernel, 'admin');
        $crawler = $admin->request('GET', self::PAGE);
        self::assertSame(200, $admin->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter(self::FIELDSET));
        self::assertStringNotContainsString('app_mode', (string) $admin->getResponse()->getContent());

        // The admin's own form (and CSRF token) plus the attached fieldset.
        $form   = $this->sectionForm($crawler);
        $values = $form->getPhpValues();
        foreach ($forged as $root => $children) {
            self::assertIsArray($children);
            self::assertIsArray($values[$root]);
            $added = array_diff_key($children, $values[$root]);
            self::assertNotSame([], $added, 'the permitted page carries the attached fieldset');
            $values[$root] += $added;
            $values[$root]['team_id'] = 'T0000000001';
        }
        $admin->request('POST', self::PAGE, $values);

        self::assertSame(422, $admin->getResponse()->getStatusCode());
        self::assertSame([], $this->storedKeys($kernel), 'nothing is saved, the Slack fields included');

        // Its own page is refused too.
        $admin->request('GET', '/admin/settings/sections/slack_import');
        self::assertSame(403, $admin->getResponse()->getStatusCode());

        // The admin still saves the Slack fields, and the attached value stays as it was.
        $this->settings($kernel)->save('slack_import', ['app_mode' => 'distributed']);
        $crawler = $admin->request('GET', self::PAGE);
        $form    = $this->sectionForm($crawler);
        $this->fill($form, $crawler, 'team_id', 'T0000000002');
        $admin->submit($form);
        self::assertTrue($admin->getResponse()->isRedirect(self::PAGE));
        self::assertSame('T0000000002', $this->settings($kernel)->getString('slack.team_id'));
        self::assertSame('distributed', $this->settings($kernel)->getString('slack_import.app_mode'));
    }

    public function testAFieldSetByTheEnvironmentIsShownLocked(): void
    {
        $kernel = $this->bootHost(envAppMode: 'distributed');
        $client = $this->client($kernel, 'owner');

        $crawler = $client->request('GET', self::PAGE);
        self::assertCount(1, $crawler->filter(self::FIELDSET . ' select[name$="[app_mode]"][disabled]'));
        self::assertStringContainsString('Set by SLACK_APP_MODE in the server environment', $crawler->filter(self::FIELDSET)->text());
        self::assertSame('distributed', $this->settings($kernel)->getString('slack_import.app_mode'));

        // A forged value for the locked row is ignored.
        $form   = $this->sectionForm($crawler);
        $values = $form->getPhpValues();
        $name   = (string) $crawler->filter(self::FIELDSET . ' select')->attr('name');
        parse_str(urlencode($name) . '=internal', $posted);
        $client->request('POST', self::PAGE, array_replace_recursive($values, $posted));
        self::assertTrue($client->getResponse()->isRedirect(self::PAGE));
        self::assertSame('distributed', $this->settings($kernel)->getString('slack_import.app_mode'));
        self::assertNotContains('slack_import.app_mode', $this->storedKeys($kernel));

        $this->expectException(InvalidSettingValueException::class);
        $this->settings($kernel)->save('slack_import', ['app_mode' => 'internal']);
    }

    public function testAttachToTheConfiguredSectionName(): void
    {
        $kernel  = $this->bootHost('chat');
        $client  = $this->client($kernel, 'owner');
        $crawler = $client->request('GET', '/admin/settings/sections/chat');

        self::assertSame(200, $client->getResponse()->getStatusCode());
        $form = $this->sectionForm($crawler);
        $this->fill($form, $crawler, 'app_mode', 'distributed');
        $client->submit($form);
        self::assertTrue($client->getResponse()->isRedirect('/admin/settings/sections/chat'));
        self::assertSame('distributed', $this->settings($kernel)->getString('slack_import.app_mode'));
    }

    /**
     * The configuration of the documented recipe.
     */
    private function bootHost(string $slackSection = 'slack', ?string $envAppMode = null): SlackKitTestKernel
    {
        return $this->bootKernel(
            ['credentials' => ['settings_section' => $slackSection]],
            build: static function (ContainerBuilder $container) use ($slackSection, $envAppMode): void {
                $container->loadFromExtension('nowo_instance_settings', [
                    'attached_sections' => [$slackSection => ['slack_import']],
                    'security'          => ['area_roles' => [
                        $slackSection  => ['ROLE_ADMIN'],
                        'slack_import' => ['ROLE_SUPER_ADMIN'],
                        // Required by InstanceSettings as soon as any section has its own roles.
                        '_portability' => ['ROLE_SUPER_ADMIN'],
                    ]],
                ]);
                $container->register(SlackImportSettingsSection::class)->setAutowired(true)->setAutoconfigured(true);
                if ($envAppMode !== null) {
                    $container->register(SlackAppModeEnvLoader::class)->setArguments([$envAppMode])->addTag('container.env_var_loader');
                }
            },
        );
    }

    private function sectionForm(Crawler $crawler): Form
    {
        return $crawler->filter('form')->reduce(static fn (Crawler $f): bool => !str_contains((string) $f->attr('action'), 'test-connection'))->first()->form();
    }

    private function fill(Form $form, Crawler $crawler, string $field, string $value): void
    {
        $name        = (string) $crawler->filter('[name$="[' . $field . ']"]')->attr('name');
        $form[$name] = $value;
    }

    /**
     * @return list<string> `section.name` of every stored row
     */
    private function storedKeys(SlackKitTestKernel $kernel): array
    {
        $doctrine = $kernel->getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $keys = [];
        foreach ($doctrine->getRepository(SettingValue::class)->findAll() as $row) {
            $keys[] = $row->getSection() . '.' . $row->getName();
        }

        return $keys;
    }
}
