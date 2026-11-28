<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\PasswordResetCodeNotification;
use App\Notifications\SetPasswordCodeNotification;
use App\Notifications\TwoFactorEmailCodeNotification;
use App\Notifications\VerifyEmailCodeNotification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CodeMailTemplateTest extends TestCase
{
    public static function codeMails(): array
    {
        return [
            'verificación de correo' => [fn () => new VerifyEmailCodeNotification('482915', 30), 'Confirma tu correo', true],
            'recuperar contraseña' => [fn () => new PasswordResetCodeNotification('482915'), 'Restablece tu contraseña', false],
            'crear contraseña' => [fn () => new SetPasswordCodeNotification('482915', 10), 'Confirma que eres tú', false],
            'dos pasos' => [fn () => new TwoFactorEmailCodeNotification('482915'), 'Confirma que eres tú', false],
        ];
    }

    #[DataProvider('codeMails')]
    public function test_code_mail_is_branded_and_escapes_user_data(\Closure $make, string $heading, bool $hasAction): void
    {
        config(['app.frontend_url' => 'https://charbook.test']);
        $user = new User(['name' => '<script>alert(1)</script> Ana', 'email' => 'ana@example.com']);

        $mail = $make()->toMail($user);
        $html = (string) $mail->render();

        $this->assertStringContainsString('482915', $html);
        $this->assertStringContainsString($heading, $html);
        $this->assertStringContainsString('CharBook', $html);
        $this->assertStringContainsString('src="data:image/png;base64,', $html);
        $this->assertStringContainsString('lang="es"', $html);
        $this->assertStringContainsString('https://charbook.test/privacidad', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; Ana', $html);
        $this->assertSame($hasAction, str_contains($html, 'https://charbook.test/ajustes/seguridad#verificar-correo'));
        $this->assertStringNotContainsString('482915', $mail->subject);
        $this->assertStringContainsString('CharBook Library', $mail->subject);

        $text = view($mail->view[1], $mail->data())->render();
        $this->assertStringContainsString('Tu código: 482915', $text);
        $this->assertStringNotContainsString('<td', $text);
    }

    public function test_preheader_never_contains_the_code(): void
    {
        $mail = (new VerifyEmailCodeNotification('482915', 30))->toMail(new User(['name' => 'Ana']));

        $this->assertStringNotContainsString('482915', $mail->viewData['preheader']);
    }
}
