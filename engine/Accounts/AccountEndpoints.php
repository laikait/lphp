<?php

declare(strict_types=1);

namespace App\Engine\Accounts;

use App\Engine\Asset\AssetKind;
use App\Engine\Asset\AssetManager;
use App\Engine\Auth\Account;
use App\Engine\Auth\AuthManager;
use App\Engine\Auth\EmailVerification;
use App\Engine\Auth\Password;
use App\Engine\Auth\PasswordReset;
use App\Engine\Auth\TwoFactor;
use App\Engine\Auth\TwoFactorResult;
use App\Engine\Config\Config;
use App\Engine\Container\Container;
use App\Engine\Http\HttpException;
use App\Engine\Http\JsonResponse;
use App\Engine\Http\RedirectResponse;
use App\Engine\Http\Request;
use App\Engine\Http\Response;
use App\Engine\Mail\Mailer;
use App\Engine\Mail\Message;
use App\Engine\Routing\AppUrl;
use App\Engine\Routing\Router;
use App\Engine\Security\Csrf;
use App\Engine\Security\Secret;
use App\Engine\Security\Signer;
use App\Engine\Session\Session;

final class AccountEndpoints
{
    public const CHALLENGE_FORM = 'two_factor.challenge';

    public function __construct(
        private readonly Accounts $accounts,
        private readonly AuthManager $auth,
        private readonly TwoFactor $twoFactor,
        private readonly Password $password,
        private readonly PasswordReset $reset,
        private readonly EmailVerification $verification,
        private readonly Csrf $csrf,
        private readonly Config $config,
        private readonly Mailer $mailer,
        private readonly AppUrl $urls,
        private readonly Signer $signer,
        private readonly Router $router,
        private readonly ?AssetManager $assets = null,
    ) {
        if ($auth->provider() !== $accounts) {
            throw new \LogicException('The Accounts starter requires its own UserProvider binding.');
        }
    }

    public function csrf(Request $request): JsonResponse
    {
        return $this->reply(['csrf' => $this->csrf->token($request)]);
    }

    public function signIn(Request $request, Container $container): JsonResponse
    {
        $result = $this->twoFactor->attempt($this->field($request, 'email'), new Secret($this->field($request, 'password')));
        if ($result !== TwoFactorResult::Failed) {
            $container->get(Session::class)->forget(SocialSignIn::RETURN_PATH);
        }

        return match ($result) {
            TwoFactorResult::Failed => throw HttpException::unauthorized('Invalid sign-in credentials.'),
            TwoFactorResult::ChallengeRequired => $this->reply(['challenge_required' => true], 202),
            TwoFactorResult::LoggedIn => $this->me(),
        };
    }

    public function challengeForm(Request $request): Response
    {
        if (!$this->twoFactor->pending()) {
            throw HttpException::notFound();
        }

        return $this->challengePage($request, 200);
    }

    public function challenge(Request $request, Container $container): Response
    {
        $browser = $request->input('response') === 'redirect' && !$request->expectsJson();
        if ($this->twoFactor->challenge($this->field($request, 'code')) === null) {
            if ($browser && $this->twoFactor->pending()) {
                return $this->challengePage($request, 401);
            }

            throw HttpException::unauthorized('The sign-in challenge was not accepted.');
        }

        $return = $container->get(Session::class)->pull(SocialSignIn::RETURN_PATH);
        if ($browser) {
            return new RedirectResponse(\is_string($return) ? $return : $request->basePath() . '/', 303, ['Cache-Control' => 'no-store']);
        }

        return $this->me();
    }

    private function challengePage(Request $request, int $status): Response
    {
        $error = $status === 401 ? '<p role="alert">That code was not accepted. Try again.</p>' : '';

        return $this->form(
            $request,
            'Two-factor sign-in',
            $this->router->url('accounts.challenge'),
            $error . '<input type="hidden" name="response" value="redirect">'
                . '<label>Authenticator or recovery code <input name="code" autocomplete="one-time-code" maxlength="64" required></label>',
            $status,
        );
    }

    public function register(Request $request): JsonResponse
    {
        if (!$this->config->bool('Accounts.public_registration')) {
            throw HttpException::notFound();
        }
        $this->requireSigning();
        [$first, $middle, $last] = $this->nameParts($request);
        $account = $this->accounts->register($this->field($request, 'email'), $first, $this->newPassword($request), $middle, $last);
        $this->verification->send($account);

        return $this->reply(['created' => true], 201);
    }

    public function acceptForm(Request $request): Response
    {
        return $this->tokenForm(
            $request,
            'Accept account invitation',
            'accounts.accept',
            '<label>First name <input name="first_name" maxlength="120" autocomplete="given-name" required></label>'
            . '<label>Middle name <input name="middle_name" maxlength="120" autocomplete="additional-name"></label>'
            . '<label>Last name <input name="last_name" maxlength="120" autocomplete="family-name"></label>'
            . '<label for="account-password">Password</label> <input id="account-password" name="password" type="password" autocomplete="new-password" required>',
        );
    }

    public function accept(Request $request): JsonResponse
    {
        [$first, $middle, $last] = $this->nameParts($request);
        $this->accounts->accept($this->field($request, 'token'), $first, $this->newPassword($request), $middle, $last);

        return $this->reply(['created' => true], 201);
    }

    public function forgot(Request $request): JsonResponse
    {
        $this->requireSigning();
        $this->reset->request($this->field($request, 'email'), $request->ip());

        return $this->reply(['accepted' => true], 202);
    }

    public function resetForm(Request $request): Response
    {
        return $this->tokenForm(
            $request,
            'Reset password',
            'password.reset',
            '<label for="account-password">New password</label> <input id="account-password" name="password" type="password" autocomplete="new-password" required>',
        );
    }

    public function reset(Request $request): JsonResponse
    {
        $this->requireSigning();
        if ($this->reset->reset($this->field($request, 'token'), $this->newPassword($request)) === null) {
            throw HttpException::notFound();
        }

        return $this->reply(['reset' => true]);
    }

    public function verifyForm(Request $request): Response
    {
        return $this->tokenForm($request, 'Verify email address', 'email.verify');
    }

    public function verify(Request $request): JsonResponse
    {
        $this->requireSigning();
        if ($this->verification->verify($this->field($request, 'token')) === null) {
            throw HttpException::notFound();
        }

        return $this->reply(['verified' => true]);
    }

    public function me(): JsonResponse
    {
        $account = $this->current();
        $identity = $account->identity;

        return $this->reply([
            'id' => $identity->id, 'name' => $identity->name, 'email' => $this->accounts->emailFor($account),
            'first_name' => $identity->attribute('first_name'),
            'middle_name' => $identity->attribute('middle_name'),
            'last_name' => $identity->attribute('last_name'),
            'roles' => $identity->roles, 'email_verified' => $this->accounts->isEmailVerified($account),
            'totp_enabled' => $this->twoFactor->isEnabled($account),
        ]);
    }

    public function profile(Request $request): JsonResponse
    {
        $this->accounts->updateNameParts($this->current(), $this->submittedNames($request));

        return $this->me();
    }

    public function signOut(): JsonResponse
    {
        $this->auth->logout();

        return $this->reply(['authenticated' => false]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $account = $this->reauthenticate($request, factor: true);
        $this->accounts->resetPassword($account, $this->password->hash($this->newPassword($request)));
        $this->auth->logout();

        return $this->reply(['changed' => true]);
    }

    public function sendVerification(): JsonResponse
    {
        $this->requireSigning();
        $account = $this->current();
        if (!$this->accounts->isEmailVerified($account)) {
            $this->verification->send($account);
        }

        return $this->reply(['accepted' => true], 202);
    }

    public function beginTotp(Request $request): JsonResponse
    {
        $this->requireSigning();
        $account = $this->reauthenticate($request);
        if ($this->twoFactor->isEnabled($account)) {
            throw new HttpException(409, 'Two-factor authentication is already enabled.');
        }
        $enrolment = $this->twoFactor->begin($account, $this->accounts->emailFor($account));

        return $this->reply(['secret' => $enrolment->secret, 'uri' => $enrolment->uri, 'qr_svg' => $enrolment->qrSvg]);
    }

    public function confirmTotp(Request $request): JsonResponse
    {
        $account = $this->reauthenticate($request);
        if ($this->twoFactor->isEnabled($account)) {
            throw new HttpException(409, 'Two-factor authentication is already enabled.');
        }
        $codes = $this->twoFactor->confirm($account, $this->field($request, 'code'));
        if ($codes === null) {
            throw HttpException::badRequest('The enrolment code was not accepted.');
        }

        return $this->reply(['recovery_codes' => $codes]);
    }

    public function recovery(Request $request): JsonResponse
    {
        $account = $this->reauthenticate($request, factor: true);
        if (!$this->twoFactor->isEnabled($account)) {
            throw new HttpException(409, 'Enable two-factor authentication first.');
        }

        return $this->reply(['recovery_codes' => $this->twoFactor->regenerateRecoveryCodes($account)]);
    }

    public function disableTotp(Request $request): JsonResponse
    {
        $this->twoFactor->disable($this->reauthenticate($request, factor: true));

        return $this->reply(['totp_enabled' => false]);
    }

    public function adminList(Request $request): JsonResponse
    {
        $offset = \max(0, (int) \filter_var($request->query('offset', '0'), \FILTER_VALIDATE_INT));

        return $this->reply(['accounts' => $this->accounts->listing($offset)]);
    }

    public function invite(Request $request): JsonResponse
    {
        $email = Accounts::validEmail($this->field($request, 'email'));
        $this->urls->route('accounts.accept');
        $link = $this->urls->route('accounts.accept', ['token' => $this->accounts->invite($email)]);
        $this->mailer->queue(Message::create()->to($email)->subject('Your account invitation')->text($link));

        return $this->reply(['accepted' => true], 202);
    }

    public function promote(Request $request, string $id): JsonResponse
    {
        $this->reauthenticate($request, factor: true);
        $this->accounts->promote($id);

        return $this->reply(['promoted' => true]);
    }

    public function demote(Request $request, string $id): JsonResponse
    {
        $this->reauthenticate($request, factor: true);
        $this->accounts->demote($id);

        return $this->reply(['demoted' => true]);
    }

    public function suspend(Request $request, string $id): JsonResponse
    {
        $this->reauthenticate($request, factor: true);
        $this->accounts->suspend($id);

        return $this->reply(['active' => false]);
    }

    public function reactivate(Request $request, string $id): JsonResponse
    {
        $this->reauthenticate($request, factor: true);
        $this->accounts->reactivate($id);

        return $this->reply(['active' => true]);
    }

    private function current(): Account
    {
        return $this->accounts->byId($this->auth->identity()->id) ?? throw HttpException::unauthorized();
    }

    private function reauthenticate(Request $request, bool $factor = false): Account
    {
        $account = $this->current();
        if (!$this->password->verify(new Secret($this->field($request, 'current_password')), $account->passwordHash)) {
            throw HttpException::unauthorized('The current password was not accepted.');
        }
        if ($factor && $this->twoFactor->isEnabled($account)) {
            $code = $this->field($request, 'code');
            $this->twoFactor->start($account);
            if ($this->twoFactor->challenge($code)?->id !== $account->identity->id) {
                throw HttpException::unauthorized('The two-factor code was not accepted.');
            }
        }

        return $account;
    }

    private function requireSigning(): void
    {
        if (!$this->signer->isConfigured()) {
            throw HttpException::serviceUnavailable(message: 'Configure APP_KEY before sending or accepting account links.');
        }
    }

    private function newPassword(Request $request): Secret
    {
        return Accounts::validPassword($this->field($request, 'password'));
    }

    private function field(Request $request, string $key): string
    {
        $value = $request->input($key);
        if (!\is_string($value) || $value === '' || \strlen($value) > 4096) {
            throw HttpException::badRequest('Missing or invalid ' . $key . '.');
        }

        return $value;
    }

    /** @return array{string, ?string, ?string} */
    private function nameParts(Request $request): array
    {
        $parts = $this->submittedNames($request);

        return [
            $parts['first_name'] ?? throw HttpException::badRequest('Send a first_name.'),
            $parts['middle_name'] ?? null,
            $parts['last_name'] ?? null,
        ];
    }

    /** @return array<string, ?string> */
    private function submittedNames(Request $request): array
    {
        $input = $request->input();
        $parts = [];
        foreach (Accounts::NAME_FIELDS as $key) {
            if (!\array_key_exists($key, $input)) {
                continue;
            }
            $value = $input[$key];
            if ($value !== null && !\is_string($value)) {
                throw HttpException::badRequest('Invalid ' . $key . '.');
            }
            $parts[$key] = $value;
        }

        return $parts === [] ? ['first_name' => $this->field($request, 'name'), 'middle_name' => null, 'last_name' => null] : $parts;
    }

    private function tokenForm(Request $request, string $title, string $route, string $fields = ''): Response
    {
        $token = $request->query('token');
        if (!\is_string($token) || $token === '' || \strlen($token) > 4096) {
            throw HttpException::notFound();
        }
        $escaped = \htmlspecialchars($token, \ENT_QUOTES, 'UTF-8');

        return $this->form($request, $title, $this->router->url($route), "<input type=\"hidden\" name=\"token\" value=\"$escaped\">" . $fields);
    }

    private function form(Request $request, string $title, string $action, string $fields, int $status = 200): Response
    {
        $csrf = \htmlspecialchars($this->csrf->token($request), \ENT_QUOTES, 'UTF-8');
        $action = \htmlspecialchars($action, \ENT_QUOTES, 'UTF-8');
        $ui = !$this->assets?->exists(AssetKind::Core, null, 'images/laika.svg') ? '' : '<link rel="icon" type="image/svg+xml" href="'
            . \htmlspecialchars($this->assets->core('images/laika.svg'), ENT_QUOTES, 'UTF-8') . '">';
        if (\str_contains($fields, 'type="password"')
            && $this->assets?->exists(AssetKind::Core, null, 'css/laika-ui.css')
            && $this->assets->exists(AssetKind::Core, null, 'js/laika-ui.js')) {
            $ui .= '<link rel="stylesheet" href="' . \htmlspecialchars($this->assets->core('css/laika-ui.css'), ENT_QUOTES, 'UTF-8') . '">'
                . '<script type="module" src="' . \htmlspecialchars($this->assets->core('js/laika-ui.js'), ENT_QUOTES, 'UTF-8') . '"></script>';
        }
        $html = '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . "<title>$title</title>$ui<main><h1>$title</h1><form data-laika-form=\"account\" method=\"post\" action=\"$action\">"
            . "<input type=\"hidden\" name=\"_token\" value=\"$csrf\">"
            . $fields . '<button type="submit">Continue</button></form></main></html>';

        return new Response($html, $status, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    /** @param array<string, mixed> $body */
    private function reply(array $body, int $status = 200): JsonResponse
    {
        return new JsonResponse($body, $status, ['Cache-Control' => 'no-store']);
    }
}
