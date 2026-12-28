<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Web;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Devices\DeviceRecord;
use TrackingPlatform\Positions\PositionPoint;
use TrackingPlatform\Shared\View\View;
use TrackingPlatform\Tracking\TrackRecord;
use TrackingPlatform\Users\OperatorUserRecord;
use TrackingPlatform\Users\UserRecord;

final class TemplateActionsTest extends TestCase
{
    private View $view;

    protected function setUp(): void
    {
        $this->view = new View(dirname(__DIR__, 3) . '/source/templates', 'de');
    }

    public function testHeaderLinksToTheBundledFlasherBeforeAndAfterLogin(): void
    {
        foreach (['de' => 'USB-Flasher', 'en' => 'USB Flasher'] as $locale => $label) {
            $view = new View(dirname(__DIR__, 3) . '/source/templates', $locale);
            foreach ([false, true] as $authenticated) {
                $html = $view->render('layout', [
                    'title' => 'Test', 'content' => '', 'navigation' => ['authenticated' => $authenticated],
                ]);
                self::assertStringContainsString('href="assets/flasher/" target="_blank" rel="noopener">' . $label . '</a>', $html);
            }
        }
    }

    public function testDeviceFormUsesQueryRouteAction(): void
    {
        $action = $this->view->route('de/geraete/neu');
        $owner = new UserRecord(1, 'usr_owner', 'owner@example.test', 'hash', 'active', new \DateTimeImmutable(), 0, null, null, null, 'de', null, null, null, new \DateTimeImmutable(), new \DateTimeImmutable());
        $html = $this->view->render('devices/form', ['csrf' => 'csrf', 'values' => ['name' => '', 'description' => '', 'owner_email' => $owner->email, 'device_type_public_id' => '', 'device_token' => ''], 'errors' => [], 'action' => $action, 'owners' => [$owner], 'device_types' => [], 'device_types_by_owner' => [$owner->email => []]]);
        self::assertStringContainsString('action="' . $action . '"', $html);
        self::assertStringNotContainsString('action="de/geraete/neu"', $html);
    }

    public function testSharingActionsUseUnifiedManagementRoute(): void
    {
        $device = new DeviceRecord(1, 'dev_public', 1, null, 'Tracker', null, null, null, null, new \DateTimeImmutable(), new \DateTimeImmutable());
        $grantAction = $this->view->route('de/freigaben/registriert');
        $sharing = $this->view->render('sharing/manage', [
            'view' => 'add', 'devices' => [$device], 'device_names' => [1 => 'Tracker'],
            'grants' => [], 'links' => [], 'csrf' => 'csrf', 'management_route' => 'de/freigaben',
            'grant_action' => $grantAction, 'anonymous_action' => $this->view->route('de/freigaben/anonym'),
            'link_revoke_actions' => [],
        ]);
        self::assertStringContainsString('action="' . $grantAction . '"', $sharing);
        self::assertStringNotContainsString('action="de/geraete', $sharing);
        self::assertStringNotContainsString('Gerät auswählen', $sharing);
        self::assertStringContainsString('<option value="account">Gesamtes Konto</option>', $sharing);
        self::assertStringContainsString('<option value="dev_public">Tracker</option>', $sharing);
    }

    public function testSharingCurrentViewShowsEmptyStateWithoutDevices(): void
    {
        $html = $this->view->render('sharing/manage', [
            'view' => 'current', 'devices' => [], 'device_names' => [],
            'grants' => [], 'links' => [], 'csrf' => 'csrf', 'management_route' => 'de/freigaben',
            'grant_action' => $this->view->route('de/freigaben/registriert'),
            'anonymous_action' => $this->view->route('de/freigaben/anonym'), 'link_revoke_actions' => [],
        ]);

        self::assertStringContainsString('Keine aktiven Freigaben.', $html);
        self::assertStringNotContainsString('name="grantee_email"', $html);
        self::assertStringNotContainsString('name="name"', $html);
        self::assertStringNotContainsString('type="submit"', $html);
    }

    public function testSharingAddViewScopeDropdownListsAccountFirstThenDevices(): void
    {
        $now = new \DateTimeImmutable();
        $first = new DeviceRecord(1, 'dev_first', 1, null, 'First', null, null, null, null, $now, $now);
        $selected = new DeviceRecord(2, 'dev_selected', 1, null, 'Selected', null, null, null, null, $now, $now);
        $html = $this->view->render('sharing/manage', [
            'view' => 'add', 'devices' => [$first, $selected], 'device_names' => [1 => 'First', 2 => 'Selected'],
            'grants' => [], 'links' => [], 'csrf' => 'csrf',
            'management_route' => 'de/freigaben',
            'grant_action' => $this->view->route('de/freigaben/registriert'),
            'anonymous_action' => $this->view->route('de/freigaben/anonym'),
            'link_revoke_actions' => [],
        ]);

        self::assertStringContainsString('href="index.php?route=de%2Ffreigaben&amp;view=add"', $html);
        self::assertStringContainsString('<option value="account">Gesamtes Konto</option>', $html);
        self::assertLessThan(strpos($html, '<option value="dev_first">First</option>'), strpos($html, '<option value="account">Gesamtes Konto</option>'));
        self::assertStringContainsString('<option value="dev_first">First</option>', $html);
        self::assertStringContainsString('<option value="dev_selected">Selected</option>', $html);
        self::assertStringContainsString('action="' . $this->view->route('de/freigaben/registriert') . '"', $html);
        self::assertStringContainsString('name="grantee_email"', $html);
    }

    public function testCreatedShareOffersReturnToCentralSharingPageWhenProvided(): void
    {
        $action = $this->view->route('de/freigaben', ['device' => 'dev_public']);
        $html = $this->view->render('sharing/created', ['link' => 'https://example.test/share/token', 'back_action' => $action]);

        self::assertStringContainsString('href="' . $this->view->escape($action) . '"', $html);
        self::assertStringContainsString('Zurück', $html);
    }

    public function testAuthenticatedLayoutShowsOnlyRolePermittedNavigation(): void
    {
        $operatorPage = $this->view->page('Title', 'error', ['status' => 200, 'message' => 'ok'], [
            'authenticated' => true,
            'operator' => true,
            'csrf' => 'csrf',
            'logout_action' => $this->view->route('de/abmelden'),
        ]);
        self::assertStringContainsString('de%2Ffirmware', $operatorPage);
        self::assertStringContainsString('de%2Fbenutzer', $operatorPage);
        self::assertStringContainsString('de%2Fabmelden', $operatorPage);
        self::assertStringContainsString('de%2Ffreigaben', $operatorPage);
        self::assertTrue(strpos($operatorPage, 'de%2Fgeraetetypen') < strpos($operatorPage, 'de%2Ffreigaben'));
        self::assertTrue(strpos($operatorPage, 'de%2Ffreigaben') < strpos($operatorPage, 'de%2Ffirmware'));

        $userPage = $this->view->page('Title', 'error', ['status' => 200, 'message' => 'ok'], [
            'authenticated' => true,
            'operator' => false,
            'csrf' => 'csrf',
            'logout_action' => $this->view->route('de/abmelden'),
        ]);
        self::assertStringNotContainsString('de%2Ffirmware', $userPage);
        self::assertStringNotContainsString('de%2Fbenutzer', $userPage);
        self::assertStringContainsString('de%2Ffreigaben', $userPage);
        self::assertTrue(strpos($userPage, 'de%2Fgeraetetypen') < strpos($userPage, 'de%2Ffreigaben'));

        $englishView = new View(dirname(__DIR__, 3) . '/source/templates', 'en');
        $englishPage = $englishView->page('Title', 'error', ['status' => 200, 'message' => 'ok'], ['authenticated' => true, 'operator' => false]);
        self::assertTrue(strpos($englishPage, 'en%2Fdevice-types') < strpos($englishPage, 'en%2Fshares'));
    }

    public function testPublicLayoutShowsManualLanguageSelector(): void
    {
        $page = $this->view->page('Title', 'error', ['status' => 200, 'message' => 'ok'], [
            'public_language_routes' => [
                'de' => $this->view->route('de/anmelden', ['lang' => 'de']),
                'en' => $this->view->route('en/login', ['lang' => 'en']),
            ],
        ]);

        self::assertStringContainsString('lang="de"', $page);
        self::assertStringContainsString('lang="en"', $page);
        self::assertStringContainsString('de%2Fanmelden', $page);
        self::assertStringContainsString('en%2Flogin', $page);
    }

    public function testAuthenticatedLayoutOmitsReauthenticationDialog(): void
    {
        foreach (['de', 'en'] as $locale) {
            $view = new View(dirname(__DIR__, 3) . '/source/templates', $locale);
            $page = $view->page('Title', 'error', ['status' => 200, 'message' => 'ok'], [
                'authenticated' => true,
                'operator' => false,
                'csrf' => 'csrf',
                'logout_action' => $view->route($locale === 'en' ? 'en/logout' : 'de/abmelden'),
            ]);

            self::assertStringNotContainsString('data-reauthentication-dialog', $page);
            self::assertStringNotContainsString('data-reauthentication-password', $page);
        }
    }

    public function testAccountFormsShowInlineCurrentPasswordAndLegalBannerAboveLanguage(): void
    {
        $now = new \DateTimeImmutable();
        $user = new UserRecord(1, 'usr_owner', 'owner@example.test', 'hash', 'active', $now, 0, null, null, null, 'de', null, null, null, $now, $now);
        $account = $this->view->render('auth/account', [
            'csrf' => 'csrf',
            'user' => $user,
            'legal_current' => false,
            'terms_version' => 'terms-v1',
            'privacy_version' => 'privacy-v1',
            'terms_url' => 'terms',
            'privacy_url' => 'privacy',
            'notice' => '',
            'errors' => [],
            'action' => 'index.php?route=de/konto',
            'preferred_locale' => 'de',
        ]);
        self::assertSame(3, preg_match_all('/<input[^>]+name="current_password"/s', $account));
        self::assertSame(0, preg_match_all('/<noscript>.*?name="current_password".*?<\/noscript>/s', $account));
        self::assertStringNotContainsString('data-reauthentication-required', $account);
        self::assertStringContainsString('Bitte bestätige die aktuellen Rechtstexte', $account);
        $legalPos = strpos($account, 'Aktuelle Rechtstexte bestätigen');
        $languagePos = strpos($account, '<h2>Sprache</h2>');
        self::assertIsInt($legalPos);
        self::assertIsInt($languagePos);
        self::assertLessThan($languagePos, $legalPos);

        $operators = $this->view->render('operators/list', [
            'users' => [new OperatorUserRecord(2, 'usr_target', 'target@example.test', 'active', false)],
            'csrf' => 'csrf',
            'role_action' => 'role',
            'suspend_action' => 'suspend',
            'unsuspend_action' => 'unsuspend',
            'delete_action' => 'delete',
        ]);
        self::assertStringNotContainsString('name="current_password"', $operators);
        self::assertStringNotContainsString('data-reauthentication-required', $operators);
    }

    public function testDeviceSettingsAndCreateFormMatchTokenAndNoOverlayContract(): void
    {
        $now = new \DateTimeImmutable();
        $device = new DeviceRecord(1, 'dev_public', 1, null, 'Tracker', null, null, null, null, $now, $now);
        $settings = $this->view->render('devices/settings', [
            'device' => $device,
            'status' => 'offline',
            'overview' => ['warnings' => []],
            'readings' => [],
            'telemetry_endpoint' => 'telemetry',
            'csrf' => 'csrf',
            'edit_action' => 'edit',
            'delete_action' => 'delete',
            'token_action' => 'token',
            'token_revoke_action' => 'revoke',
            'token_prefix' => '',
            'device_types' => [],
            'snapshot' => ['hardware' => null, 'firmware' => null, 'assignments' => [], 'hardware_report_command' => null],
            'can_manage' => true,
        ]);
        self::assertStringNotContainsString('data-reauthentication-required', $settings);
        self::assertStringNotContainsString('name="current_password"', $settings);
        self::assertStringContainsString('class="token-revoke-form"', $settings);
        self::assertStringNotContainsString('href="shares"', $settings);

        $create = $this->view->render('devices/form', [
            'csrf' => 'csrf',
            'values' => ['name' => '', 'description' => '', 'owner_email' => 'owner@example.test', 'device_type_public_id' => '', 'device_token' => ''],
            'errors' => [],
            'action' => 'create',
            'owners' => [],
            'device_types' => [],
            'device_types_by_owner' => [],
        ]);
        self::assertStringContainsString('name="device_token"', $create);
        self::assertStringContainsString('Geräteeinstellungen', $create);
    }

    public function testEveryDeviceSubpageHasExactlyOneBackButtonToTheDevicePage(): void
    {
        $now = new \DateTimeImmutable();
        $device = new DeviceRecord(1, 'dev_public', 1, null, 'Tracker', null, null, null, null, $now, $now);
        foreach (['de', 'en'] as $locale) {
            $view = new View(dirname(__DIR__, 3) . '/source/templates', $locale);
            $settings = [
                'device' => $device,
                'csrf' => 'csrf',
                'edit_action' => 'edit',
                'delete_action' => 'delete',
                'token_action' => 'token',
                'token_revoke_action' => 'revoke',
                'token_prefix' => '',
                'token_requires_reauthentication' => false,
                'device_types' => [],
                'snapshot' => ['hardware' => null, 'firmware' => null, 'assignments' => [], 'hardware_report_command' => null],
                'can_manage' => true,
            ];
            $cases = [
                ['devices/settings', $settings],
                ['tracking/tracks', ['device' => $device, 'pending' => null, 'tracks' => [], 'offset' => 0, 'has_more' => false, 'page_action' => 'tracks']],
                ['activities/list', ['device' => $device, 'activities' => [], 'offset' => 0, 'has_more' => false, 'page_action' => 'activities']],
                ['tracking/telemetry', ['device' => $device, 'readings' => [], 'modules' => [], 'position' => null, 'hardware' => ['hardware' => null, 'firmware' => null], 'csrf' => 'csrf', 'settings_action' => 'settings', 'telemetry_endpoint' => 'telemetry']],
            ];
            $deviceRoute = $view->route(($locale === 'en' ? 'en/devices/' : 'de/geraete/') . $device->publicId);
            foreach ($cases as [$template, $data]) {
                $html = $view->render($template, $data);
                self::assertSame(1, preg_match('/<nav class="device-detail-nav".*?<\/nav>/s', $html, $navigation), $template);
                self::assertSame(1, substr_count($navigation[0], '<a '), $template);
                self::assertStringContainsString('href="' . $deviceRoute . '"', $navigation[0], $template);
                self::assertStringContainsString($locale === 'en' ? '>Back</a>' : '>Zurück</a>', $navigation[0], $template);
            }
        }
    }

    public function testDeviceDetailKeepsItsMapAndTrackControlsWithoutASeparateMapLink(): void
    {
        $now = new \DateTimeImmutable();
        $device = new DeviceRecord(1, 'dev_public', 1, null, 'Tracker', null, null, null, null, $now, $now);

        foreach (['de', 'en'] as $locale) {
            $view = new View(dirname(__DIR__, 3) . '/source/templates', $locale);
            $base = ($locale === 'en' ? 'en/devices/' : 'de/geraete/') . $device->publicId;
            $html = $view->render('devices/detail', [
                'device' => $device,
                'status' => 'offline',
                'overview' => ['warnings' => [], 'position' => null],
                'can_manage' => true,
                'pending' => null,
            ]);

            self::assertStringNotContainsString($view->route($base . ($locale === 'en' ? '/map' : '/karte')), $html);
            self::assertStringNotContainsString($view->route($base . ($locale === 'en' ? '/updates' : '/updateauftraege')), $html);
            self::assertStringNotContainsString($locale === 'en' ? 'Update assignments' : 'Updateaufträge', $html);
            self::assertStringContainsString('id="tracking-map"', $html);
            self::assertStringContainsString('data-external-refresh="true"', $html);
            self::assertStringContainsString('data-track-navigation-endpoint=', $html);
            self::assertStringContainsString('data-history-track-newer', $html);
            self::assertStringContainsString('data-history-track-older', $html);
            self::assertStringContainsString('data-history-last-track', $html);
            self::assertStringContainsString('data-history-today', $html);
            self::assertStringContainsString('data-follow-mode checked', $html);
            self::assertStringContainsString('name="from"', $html);
            self::assertStringContainsString('name="to"', $html);
        }
    }

    public function testTrackBrowserOffersActionsOnlyToManagersAndStartsWithoutASelection(): void
    {
        $now = new \DateTimeImmutable('2026-11-09T20:00:00Z');
        $device = new DeviceRecord(1, 'dev_public', 1, null, 'Tracker', null, null, null, null, $now, $now);
        foreach ([true, false] as $manage) {
            $html = $this->view->render('tracking/tracks', ['device' => $device, 'can_manage' => $manage, 'csrf' => 'csrf', 'initial_track' => null]);
            self::assertStringContainsString('data-track-browser', $html);
            self::assertStringContainsString('data-can-manage="' . ($manage ? 'true' : 'false') . '"', $html);
            self::assertStringContainsString('data-track-map-panel hidden', $html);
            self::assertStringContainsString('data-track-merge disabled', $html);
            self::assertStringContainsString('data-track-delete disabled', $html);
            self::assertStringContainsString('data-track-protected hidden', $html);
            self::assertStringNotContainsString('name="track_sources[]"', $html);
            self::assertStringNotContainsString('change_start', $html);
            self::assertStringNotContainsString('change_end', $html);
            self::assertStringContainsString('assets/track-browser.css?v=4', $html);
            self::assertStringContainsString('assets/map-view.js?v=2', $html);
            self::assertStringContainsString('assets/track-browser.js?v=5', $html);
            self::assertStringContainsString('data-map-resize-for="track-browser-map"', $html);
            $dayNext = strpos($html, 'data-track-day-next');
            $dayField = strpos($html, 'data-track-day ');
            $dayPrevious = strpos($html, 'data-track-day-previous');
            self::assertIsInt($dayNext);
            self::assertIsInt($dayField);
            self::assertIsInt($dayPrevious);
            self::assertTrue($dayNext < $dayField && $dayField < $dayPrevious);
            self::assertStringContainsString('data-track-day-next disabled aria-label="' . $this->view->text('client.track_next_day') . '">‹</button>', $html);
            self::assertStringContainsString('data-track-day-previous disabled aria-label="' . $this->view->text('client.track_previous_day') . '">›</button>', $html);
            $monthNext = strpos($html, 'data-track-month-next');
            $monthPrevious = strpos($html, 'data-track-month-previous');
            self::assertIsInt($monthNext);
            self::assertIsInt($monthPrevious);
            self::assertLessThan($monthPrevious, $monthNext);
            self::assertStringContainsString('data-track-month-next disabled aria-label="' . $this->view->text('client.track_next_month') . '">‹</button>', $html);
            self::assertStringContainsString('data-track-month-previous disabled aria-label="' . $this->view->text('client.track_previous_month') . '">›</button>', $html);
            self::assertSame(1, preg_match('/<div class="track-calendar-weekdays".*?>(.*?)<\/div>/s', $html, $weekdays));
            self::assertSame(7, substr_count($weekdays[1], '<span>'));
            self::assertStringContainsString('data-track-calendar-latest disabled>' . $this->view->text('tracks.latest_day') . '</button>', $html);
        }
    }

    public function testFirmwareSubpageAndSettingsCardFollowApnPattern(): void
    {
        $now = new \DateTimeImmutable('2026-11-09T20:00:00Z');
        $device = new DeviceRecord(1, 'dev_public', 1, null, 'Tracker', null, null, null, null, $now, $now);
        $release = new \TrackingPlatform\Firmware\FirmwareReleaseRecord(1, 'rel_public', '1.4.0', 'published', 'h707', 'rev_1', 'fw.gtfw', 'fw/key', 12, str_repeat('a', 64), 4, str_repeat('b', 64), null);
        $binaryMarker = "RAW_BIN_\xde\xad\xbe\xef" . str_repeat("\x01", 20);

        foreach (['de', 'en'] as $locale) {
            $view = new View(dirname(__DIR__, 3) . '/source/templates', $locale);
            $base = ($locale === 'en' ? 'en/devices/' : 'de/geraete/') . $device->publicId;
            $settings = $view->render('devices/settings', [
                'device' => $device,
                'csrf' => 'csrf',
                'edit_action' => 'edit',
                'delete_action' => 'delete',
                'token_action' => 'token',
                'token_revoke_action' => 'revoke',
                'token_prefix' => '',
                'token_requires_reauthentication' => false,
                'device_types' => [],
                'can_manage' => true,
            ]);
            self::assertStringContainsString('<h2>' . $view->text('devices.firmware_update') . '</h2>', $settings);
            self::assertStringContainsString('href="' . $view->route($base . '/firmware') . '">' . $view->text('devices.firmware_state_and_updates') . '</a>', $settings);
            self::assertStringNotContainsString('id="release_public_id"', $settings);

            $emptyReadOnly = $view->render('devices/updates', [
                'device' => $device,
                'snapshot' => ['hardware' => null, 'firmware' => null, 'assignments' => []],
                'can_manage' => false,
                'compatible_releases' => [$release],
                'csrf' => 'csrf_hidden',
                'firmware_action' => $view->route($base . '/firmware'),
                'back' => $view->route($base . ($locale === 'en' ? '/settings' : '/einstellungen')),
                'refresh_action' => 'refresh',
            ]);
            self::assertStringContainsString('href="' . $view->route($base . ($locale === 'en' ? '/settings' : '/einstellungen')) . '"', $emptyReadOnly);
            self::assertStringContainsString($view->text('devices.no_firmware_status_available_yet'), $emptyReadOnly);
            self::assertStringNotContainsString($view->text('devices.assign_firmware_update'), $emptyReadOnly);
            self::assertStringNotContainsString('csrf_hidden', $emptyReadOnly);
            self::assertStringNotContainsString('<form', $emptyReadOnly);

            $managedWithState = $view->render('devices/updates', [
                'device' => $device,
                'snapshot' => [
                    'hardware' => ['board_target' => 'h707', 'board_revision' => 'rev_1', 'firmware_version' => '1.2.0', 'firmware_build' => 'hw-build', 'reported_at' => '2026-11-09T19:00:00.000Z'],
                    'firmware' => ['installed_version' => '1.3.0', 'board_target' => 'h707', 'board_revision' => 'rev_1', 'sha256' => $binaryMarker, 'firmware_build' => 'ota-build', 'reported_at' => '2026-11-09T19:30:00.000Z'],
                    'assignments' => [],
                ],
                'can_manage' => true,
                'compatible_releases' => [$release],
                'csrf' => 'csrf_mgr',
                'firmware_action' => $view->route($base . '/firmware'),
                'back' => $view->route($base . ($locale === 'en' ? '/settings' : '/einstellungen')),
                'refresh_action' => 'refresh',
            ]);
            self::assertStringContainsString('1.3.0', $managedWithState);
            self::assertStringContainsString('ota-build', $managedWithState);
            self::assertStringNotContainsString('RAW_BIN_', $managedWithState);
            $formPosition = strpos($managedWithState, '<form method="post" action="' . $view->route($base . '/firmware') . '"');
            $updatesPosition = strpos($managedWithState, 'data-updates-content');
            self::assertIsInt($formPosition);
            self::assertIsInt($updatesPosition);
            self::assertLessThan($updatesPosition, $formPosition);
        }
    }

    public function testDeviceStatusRendersCompactStatusPanelAndSeparatedBootReport(): void
    {
        $now = new \DateTimeImmutable('2026-12-04T18:00:00Z');
        $device = new DeviceRecord(
            1,
            'dev_status',
            1,
            2,
            'Bus Tracker',
            null,
            $now,
            null,
            null,
            $now,
            $now,
            'owner@example.test',
            'H707 Tracker',
            'reason=power_on reset_count=4',
            $now,
        );

        foreach (['de', 'en'] as $locale) {
            $view = new View(dirname(__DIR__, 3) . '/source/templates', $locale);
            $html = $view->render('devices/status', [
                'device' => $device,
                'status' => 'online',
                'overview' => [
                    'voltage_display' => $locale === 'de' ? '3,91 V' : '3.91 V',
                    'position' => ['latitude' => 48.1, 'longitude' => 11.5, 'measured_at' => '2026-12-04T17:55:00.000Z'],
                    'warnings' => [],
                ],
            ]);

            self::assertStringContainsString('class="panel device-status-panel"', $html);
            self::assertStringContainsString('class="status-badge is-online"', $html);
            self::assertStringContainsString('<dl class="device-meta">', $html);
            self::assertStringContainsString('<details class="device-reboot-report">', $html);
            $label = $locale === 'de' ? 'Letzter Reboot-Report' : 'Last reboot report';
            self::assertStringContainsString('<span class="device-reboot-label">' . $label . '</span> <span class="device-reboot-time">', $html);
            self::assertStringNotContainsString($label . ':<time', $html);
            self::assertStringContainsString('owner@example.test', $html);
            self::assertStringContainsString('H707 Tracker', $html);
            self::assertStringContainsString('reason=power_on reset_count=4', $html);
        }
    }

    public function testTrackAdjustmentRendersWellFormedSecondaryTrackLink(): void
    {
        $device = new DeviceRecord(1, 'dev_public', 1, null, 'Tracker', null, null, null, null, new \DateTimeImmutable(), new \DateTimeImmutable());
        $html = $this->view->render('tracking/adjustment', [
            'device' => $device,
            'job' => [
                'message' => 'Done',
                'result_url' => 'index.php?route=track1',
                'result_urls' => ['index.php?route=track1', 'index.php?route=track2'],
            ],
            'refresh_action' => 'index.php?route=refresh',
        ]);

        self::assertStringContainsString(
            '<a class="button secondary" data-adjustment-secondary href="index.php?route=track2">' . $this->view->text('tracking.adjustment_second_track') . '</a>',
            $html,
        );
    }

    public function testDeviceSettingsRendersPanelsInExpectedOrder(): void
    {
        $now = new \DateTimeImmutable('2026-12-25T19:00:00Z');
        $device = new DeviceRecord(1, 'dev_public', 1, null, 'Tracker', null, null, null, null, $now, $now);

        foreach (['de', 'en'] as $locale) {
            $view = new View(dirname(__DIR__, 3) . '/source/templates', $locale);
            $base = [
                'device' => $device,
                'csrf' => 'csrf',
                'edit_action' => 'edit',
                'delete_action' => 'delete',
                'token_action' => 'token',
                'token_revoke_action' => 'revoke',
                'token_prefix' => '',
                'token_requires_reauthentication' => false,
                'device_types' => [],
            ];

            $fullHtml = $view->render('devices/settings', $base + [
                'can_manage' => true,
                'is_operator' => true,
                'track_configuration_action' => 'track-config',
                'track_configuration' => [
                    'stopped_seconds' => 180,
                    'stillness_radius_meters' => 25,
                    'minimum_movement_meters' => 50,
                ],
                'operation_mode_action' => 'operation-mode',
                'operation_mode_configuration' => [
                    'operation_mode' => 'off',
                    'applied_operation_mode' => 'off',
                    'desired_revision' => '1',
                    'applied_revision' => '1',
                    'command_status' => 'completed',
                    'result_validation_status' => 'valid',
                ],
            ]);
            preg_match_all('/<section class="panel(?: [^"]*)?">\s*<h2>(.*?)<\/h2>/s', $fullHtml, $fullMatches);
            self::assertSame([
                $view->text('devices.edit_device'),
                $view->text('devices.device_token'),
                $view->text('devices.track_configuration_settings'),
                $view->text('devices.firmware_update'),
                $view->text('apn_data.apn_data'),
                $view->text('devices.operation_mode_settings'),
                $view->text('devices.delete_device_permanently'),
            ], $fullMatches[1]);

            $readOnlyHtml = $view->render('devices/settings', $base + ['can_manage' => false]);
            preg_match_all('/<section class="panel(?: [^"]*)?">\s*<h2>(.*?)<\/h2>/s', $readOnlyHtml, $readOnlyMatches);
            self::assertSame([
                $view->text('devices.firmware_update'),
                $view->text('apn_data.apn_data'),
            ], $readOnlyMatches[1]);
        }
    }
}
