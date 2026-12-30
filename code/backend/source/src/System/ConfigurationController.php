<?php

declare(strict_types=1);

namespace TrackingPlatform\System;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Auth\AccountService;
use TrackingPlatform\Auth\CsrfService;
use TrackingPlatform\Auth\SessionRecord;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\View\View;
use TrackingPlatform\Web\AuthenticatedController;

final class ConfigurationController extends AuthenticatedController
{
    public function __construct(
        private readonly ConfigurationService $configuration,
        private readonly AccountService $accounts,
        SessionService $sessions,
        CsrfService $csrf,
        SessionConfig $sessionConfiguration,
        string $templateDirectory,
    ) {
        parent::__construct($sessions, $csrf, $sessionConfiguration, $templateDirectory);
    }

    public function registerRoutes(Router $router): void
    {
        foreach ([['de', 'de/system/einstellungen'], ['en', 'en/system/settings']] as [$locale, $route]) {
            $router->add('GET', $route, fn(Request $request, array $parameters): Response => $this->show($request, $locale));
            $router->add('POST', $route, fn(Request $request, array $parameters): Response => $this->save($request, $locale));
        }
    }

    private function show(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        $view = $this->view($locale);
        if ($session === null) {
            return Response::redirect($view->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        if (!$this->accounts->isOperator($session['record']->userId)) {
            return $this->forbidden($view, $locale, $session);
        }

        $savedParam = $request->query['saved'] ?? '';
        $notice = match ($savedParam) {
            '1' => $view->text('configuration.saved'),
            'legal' => $view->text('configuration.legal_saved'),
            default => '',
        };
        try {
            $values = $this->configuration->current($session['record']->userId);
            $legal = $this->configuration->currentLegal($session['record']->userId);
        } catch (ConfigurationException $exception) {
            if ($exception->reason === 'not_operator') {
                return $this->forbidden($view, $locale, $session);
            }
            return $this->settingsPage(
                $view,
                $locale,
                $session,
                $this->emptyRuntimeValues(),
                $this->emptyLegalValues(),
                '',
                [$view->text('configuration.error.configuration_read')],
                500,
            );
        }
        return $this->settingsPage($view, $locale, $session, $values, $legal, $notice, []);
    }

    private function save(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        $view = $this->view($locale);
        if ($session === null) {
            return Response::redirect($view->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        if (!$this->accounts->isOperator($session['record']->userId)) {
            return $this->forbidden($view, $locale, $session);
        }

        $this->requireCsrf($request, $session['raw']);
        if ($request->formString('form_section') === 'legal') {
            return $this->saveLegal($request, $view, $locale, $session);
        }

        $submittedRetention = array_key_exists('cleanup_retention_days', $request->form) ? $request->formString('cleanup_retention_days') : null;
        $submitted = [
            'idle_days' => $request->formString('idle_days'),
            'absolute_days' => $request->formString('absolute_days'),
            'from_address' => $request->formString('from_address'),
            'from_name' => $request->formString('from_name'),
            'cleanup_retention_days' => $submittedRetention ?? '',
        ];
        try {
            $this->configuration->update(
                $session['record']->userId,
                $submitted['idle_days'],
                $submitted['absolute_days'],
                $submitted['from_address'],
                $submitted['from_name'],
                $submittedRetention,
            );
        } catch (ConfigurationException $exception) {
            if ($exception->reason === 'not_operator') {
                return $this->forbidden($view, $locale, $session);
            }
            // Server-side faults (unreadable file, failed write, unexpected
            // file format) are not the caller's fault: answer 500, not 422.
            $status = in_array($exception->reason, ['configuration_read', 'configuration_write', 'configuration_format'], true) ? 500 : 422;
            $legal = $this->safeCurrentLegal($session['record']->userId);
            return $this->settingsPage($view, $locale, $session, $submitted, $legal, '', [$this->errorText($view, $exception->reason)], $status);
        }

        return Response::redirect($view->route($locale === 'en' ? 'en/system/settings' : 'de/system/einstellungen', ['saved' => '1']));
    }

    /** @param array{raw: string, record: SessionRecord} $session */
    private function saveLegal(Request $request, View $view, string $locale, array $session): Response
    {
        $submittedLegal = [
            'terms_version' => $request->formString('terms_version'),
            'privacy_version' => $request->formString('privacy_version'),
            'terms_de' => $request->formString('terms_de'),
            'terms_en' => $request->formString('terms_en'),
            'privacy_de' => $request->formString('privacy_de'),
            'privacy_en' => $request->formString('privacy_en'),
            'imprint_de' => $request->formString('imprint_de'),
            'imprint_en' => $request->formString('imprint_en'),
            'has_imprint' => trim($request->formString('imprint_de')) !== '' || trim($request->formString('imprint_en')) !== '',
        ];
        try {
            $this->configuration->updateLegal(
                $session['record']->userId,
                $submittedLegal['terms_version'],
                $submittedLegal['privacy_version'],
                $submittedLegal['terms_de'],
                $submittedLegal['terms_en'],
                $submittedLegal['privacy_de'],
                $submittedLegal['privacy_en'],
                $submittedLegal['imprint_de'],
                $submittedLegal['imprint_en'],
            );
        } catch (ConfigurationException $exception) {
            if ($exception->reason === 'not_operator') {
                return $this->forbidden($view, $locale, $session);
            }
            $status = in_array($exception->reason, ['configuration_read', 'configuration_write', 'configuration_format'], true) ? 500 : 422;
            $runtimeValues = $this->safeCurrentRuntime($session['record']->userId);
            return $this->settingsPage($view, $locale, $session, $runtimeValues, $submittedLegal, '', [$this->errorText($view, $exception->reason)], $status, true);
        }

        return Response::redirect($view->route($locale === 'en' ? 'en/system/settings' : 'de/system/einstellungen', ['saved' => 'legal']));
    }

    /**
     * @param array{raw: string, record: SessionRecord} $session
     * @param array{idle_days: float|string, absolute_days: float|string, from_address: string, from_name: string, cleanup_retention_days: int|string} $values
     * @param array{terms_version: string, privacy_version: string, terms_de: string, terms_en: string, privacy_de: string, privacy_en: string, imprint_de: string, imprint_en: string, has_imprint: bool} $legal
     * @param list<string> $errors
     * @return array<string, mixed>
     */
    private function formData(array $session, string $locale, array $values, array $legal, string $notice, array $errors, bool $legalOpen = false): array
    {
        $view = $this->view($locale);
        return [
            'csrf' => $this->csrf->issue($session['raw']),
            'action' => $view->route($locale === 'en' ? 'en/system/settings' : 'de/system/einstellungen'),
            'idle_days' => $this->formatDays($values['idle_days']),
            'absolute_days' => $this->formatDays($values['absolute_days']),
            'from_address' => $values['from_address'],
            'from_name' => $values['from_name'],
            'cleanup_retention_days' => (string) $values['cleanup_retention_days'],
            'legal' => $legal,
            'legal_open' => $legalOpen,
            'legal_urls' => [
                'terms_de' => $view->route('de/agb'),
                'terms_en' => $view->route('en/terms'),
                'privacy_de' => $view->route('de/datenschutz'),
                'privacy_en' => $view->route('en/privacy'),
                'imprint_de' => $view->route('de/impressum'),
                'imprint_en' => $view->route('en/imprint'),
            ],
            'notice' => $notice,
            'errors' => $errors,
        ];
    }

    /** @param array{raw: string, record: SessionRecord} $session */
    private function forbidden(View $view, string $locale, array $session): Response
    {
        return Response::html($this->authenticatedPage(
            $view,
            $view->text('configuration.title'),
            'error',
            ['status' => 403, 'message' => $this->browserError($view, 'forbidden')],
            $locale,
            $session,
            $this->accounts->isOperator($session['record']->userId),
        ), 403);
    }

    /**
     * @param array{raw: string, record: SessionRecord} $session
     * @param array{idle_days: float|string, absolute_days: float|string, from_address: string, from_name: string, cleanup_retention_days: int|string} $values
     * @param array{terms_version: string, privacy_version: string, terms_de: string, terms_en: string, privacy_de: string, privacy_en: string, imprint_de: string, imprint_en: string, has_imprint: bool} $legal
     * @param list<string> $errors
     */
    private function settingsPage(View $view, string $locale, array $session, array $values, array $legal, string $notice, array $errors, int $status = 200, bool $legalOpen = false): Response
    {
        return Response::html($this->authenticatedPage(
            $view,
            $view->text('configuration.title'),
            'system/settings',
            $this->formData($session, $locale, $values, $legal, $notice, $errors, $legalOpen),
            $locale,
            $session,
            true,
        ), $status);
    }

    /** @return array{idle_days: string, absolute_days: string, from_address: string, from_name: string, cleanup_retention_days: string} */
    private function emptyRuntimeValues(): array
    {
        return ['idle_days' => '', 'absolute_days' => '', 'from_address' => '', 'from_name' => '', 'cleanup_retention_days' => ''];
    }

    /** @return array{terms_version: string, privacy_version: string, terms_de: string, terms_en: string, privacy_de: string, privacy_en: string, imprint_de: string, imprint_en: string, has_imprint: bool} */
    private function emptyLegalValues(): array
    {
        return [
            'terms_version' => '',
            'privacy_version' => '',
            'terms_de' => '',
            'terms_en' => '',
            'privacy_de' => '',
            'privacy_en' => '',
            'imprint_de' => '',
            'imprint_en' => '',
            'has_imprint' => false,
        ];
    }

    /** @return array{idle_days: float|string, absolute_days: float|string, from_address: string, from_name: string, cleanup_retention_days: int|string} */
    private function safeCurrentRuntime(int $actorUserId): array
    {
        try {
            return $this->configuration->current($actorUserId);
        } catch (ConfigurationException) {
            return $this->emptyRuntimeValues();
        }
    }

    /** @return array{terms_version: string, privacy_version: string, terms_de: string, terms_en: string, privacy_de: string, privacy_en: string, imprint_de: string, imprint_en: string, has_imprint: bool} */
    private function safeCurrentLegal(int $actorUserId): array
    {
        try {
            return $this->configuration->currentLegal($actorUserId);
        } catch (ConfigurationException) {
            return $this->emptyLegalValues();
        }
    }

    private function errorText(View $view, string $reason): string
    {
        return $view->text(match ($reason) {
            'idle_days' => 'configuration.error.idle_days',
            'absolute_days' => 'configuration.error.absolute_days',
            'idle_exceeds_absolute' => 'configuration.error.idle_exceeds_absolute',
            'mail_address' => 'configuration.error.mail_address',
            'mail_name' => 'configuration.error.mail_name',
            'cleanup_retention_days' => 'configuration.error.cleanup_retention_days',
            'legal_terms_version' => 'configuration.error.legal_terms_version',
            'legal_privacy_version' => 'configuration.error.legal_privacy_version',
            'legal_terms_empty' => 'configuration.error.legal_terms_empty',
            'legal_privacy_empty' => 'configuration.error.legal_privacy_empty',
            'legal_document_invalid' => 'configuration.error.legal_document_invalid',
            'legal_document_too_large' => 'configuration.error.legal_document_too_large',
            'configuration_read' => 'configuration.error.configuration_read',
            'configuration_write' => 'configuration.error.configuration_write',
            'configuration_format' => 'configuration.error.configuration_format',
            default => 'configuration.error.generic',
        });
    }

    private function formatDays(float|string $days): string
    {
        if (!is_numeric($days)) {
            return (string) $days;
        }
        // Six decimals keep every integer second value exact: the largest
        // rounding error is 0.5e-6 days = 0.0432 s, below 0.5 s.
        $formatted = rtrim(rtrim(number_format((float) $days, 6, '.', ''), '0'), '.');

        return $formatted === '' || $formatted === '-' ? '0' : $formatted;
    }

    private function view(string $locale): View
    {
        return new View($this->templateDirectory, $locale);
    }
}
