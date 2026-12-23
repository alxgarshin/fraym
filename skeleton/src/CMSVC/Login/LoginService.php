<?php

declare(strict_types=1);

namespace App\CMSVC\Login;

use App\CMSVC\User\UserModel;
use Fraym\BaseObject\{BaseService, Controller};
use Fraym\Enum\{DbTypeEnum, ResponseErrorCodeEnum};
use Fraym\Helper\{AuthHelper, CMSVCHelper, CookieHelper, DateHelper, EmailHelper, LocaleHelper, ResponseHelper};
use Fraym\Service\AuthTokenService;

#[Controller(LoginController::class)]
class LoginService extends BaseService
{
    private const RESET_TOKEN_COOKIE = 'password_reset_token';

    private const RESET_TOKEN_TTL = 3600;

    public function remindPassword(string $em): void
    {
        $attemptsKey = 'password_reset|' . $em;
        $retryAfter = AuthTokenService::getRetryAfter($attemptsKey);

        if (!is_null($retryAfter)) {
            header('Retry-After: ' . $retryAfter);
            ResponseHelper::responseOneBlock('error', $this->LOCALE['messages']['too_many_remind_requests'], [], ResponseErrorCodeEnum::rateLimited);
        }

        AuthTokenService::registerFailedAttempt($attemptsKey);

        /** The email is looked up after the response is sent: otherwise the response time reveals whether the address is registered */
        register_shutdown_function(function () use ($em): void {
            /** After fastcgi_finish_request() the FastCGI stream is closed, so errors without a file of their own are lost */
            ini_set('error_log', INNER_PATH . 'var/log/error.log');

            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }

            $this->sendResetLink($em);
        });

        ResponseHelper::responseOneBlock('success', $this->LOCALE['messages']['reset_link_sent']);
    }

    public function rememberResetToken(string $resetToken): void
    {
        CookieHelper::batchSetCookie([self::RESET_TOKEN_COOKIE => $resetToken], time() + self::RESET_TOKEN_TTL);
    }

    public function findUserByResetToken(): ?array
    {
        $resetToken = CookieHelper::getCookie(self::RESET_TOKEN_COOKIE) ?? '';

        $userIdFormat = DB->dbType === DbTypeEnum::POSTGRESQL ? '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}' : '\d{1,10}';

        if (!preg_match('/^(' . $userIdFormat . ')\.(\d{10})\.([0-9a-f]{64})$/D', $resetToken, $tokenParts)) {
            return null;
        }

        [, $userId, $expiresAt, $signature] = $tokenParts;

        if ((int) $expiresAt <= DateHelper::getNow()) {
            return null;
        }

        $userData = DB->select('user', ['id' => $userId], true);

        return $userData && hash_equals($this->getResetSignature($userData, (int) $expiresAt), $signature) ? $userData : null;
    }

    public function saveNewPassword(string $newPassword, string $newPasswordRepeat): void
    {
        $LOCALE = $this->LOCALE['messages'];

        $userData = $this->findUserByResetToken();

        if (is_null($userData)) {
            ResponseHelper::response([['error', $LOCALE['reset_link_bad']]], ABSOLUTE_PATH . '/login/');
        }

        $this->checkNewPassword($newPassword, $newPasswordRepeat);

        DB->update('user', ['password_hashed' => AuthHelper::hashPassword($newPassword)], ['id' => $userData['id']]);
        AuthTokenService::revokeAllRefreshTokens($userData['id']);
        AuthTokenService::clearAttempts((string) $userData['login']);
        CookieHelper::batchDeleteCookie([self::RESET_TOKEN_COOKIE]);

        ResponseHelper::response([['success', $LOCALE['password_changed']]], ABSOLUTE_PATH . '/login/');
    }

    private function checkNewPassword(string $newPassword, string $newPasswordRepeat): void
    {
        $LOCALE = $this->LOCALE['messages'];

        /** @var UserModel $userModel */
        $userModel = CMSVCHelper::getModel('user');
        $minLength = $userModel->password_hashed->getMinChar();
        $maxLength = $userModel->password_hashed->getMaxChar();
        $length = mb_strlen($newPassword);

        if ($length < $minLength || $length > $maxLength) {
            ResponseHelper::responseOneBlock('error', sprintf($LOCALE['password_wrong_length'], $minLength, $maxLength), ['new_password']);
        }

        if ($newPassword !== $newPasswordRepeat) {
            ResponseHelper::responseOneBlock('error', $LOCALE['passwords_do_not_match'], ['new_password_repeat']);
        }
    }

    private function sendResetLink(string $em): void
    {
        $LOCALE = $this->LOCALE['messages'];
        $LOCALE_GLOBAL = LocaleHelper::getLocale(['global']);

        $userData = $em === '' ? false : DB->select('user', ['em' => $em], true, ['id'], 1);

        if (!$userData) {
            return;
        }

        $expiresAt = DateHelper::getNow() + self::RESET_TOKEN_TTL;
        $resetToken = $userData['id'] . '.' . $expiresAt . '.' . $this->getResetSignature($userData, $expiresAt);
        $resetLink = ABSOLUTE_PATH . '/login/action=reset_password&reset_token=' . $resetToken;

        $subject = sprintf($LOCALE['reset_link_subject'], $LOCALE_GLOBAL['sitename']);
        $message = sprintf($LOCALE['reset_link_text'], $LOCALE_GLOBAL['sitename'], $resetLink, $resetLink);

        if (!EmailHelper::sendMail($LOCALE_GLOBAL['sitename'], $LOCALE_GLOBAL['admin_mail'], $em, $subject, $message, true)) {
            error_log('Password reset email was not sent. User id: ' . $userData['id']);
        }
    }

    /** The signature includes the current password hash: once the password changes, the link stops working */
    private function getResetSignature(array $userData, int $expiresAt): string
    {
        return hash_hmac(
            'sha256',
            implode('|', ['password_reset', $userData['id'], $expiresAt, $userData['em'], $userData['password_hashed']]),
            $_ENV['PROJECT_HASH_WORD'],
        );
    }
}
