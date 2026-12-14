<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Envía un correo de prueba para comprobar la configuración de correo (Resend u otro servicio).
 *
 *   php artisan app:test-mail tu@correo.com
 */
class TestMail extends Command
{
    protected $signature = 'app:test-mail {email : Correo al que se envía la prueba}';

    protected $description = 'Envía un correo de prueba para comprobar la configuración de correo';

    public function handle(): int
    {
        $email = (string) $this->argument('email');

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('El correo indicado no es válido.');

            return self::FAILURE;
        }

        // Se muestra la configuración en uso (nunca la clave) para detectar errores de .env a simple vista
        $mailer = (string) config('mail.default');
        $this->line('Servicio de correo: ' . $mailer);

        if ($mailer === 'log') {
            $this->warn('MAIL_MAILER=log: el correo NO se envía, solo se guarda en storage/logs.');
        }

        if ($mailer === 'smtp') {
            $this->line(sprintf(
                'Servidor: %s:%s · usuario: %s',
                config('mail.mailers.smtp.host') ?? '(vacío)',
                config('mail.mailers.smtp.port') ?? '(vacío)',
                config('mail.mailers.smtp.username') ?? '(vacío)'
            ));
        }

        $this->line('Remitente: ' . config('mail.from.address'));

        try {
            Mail::raw(
                "Este es un correo de prueba del sistema del Centro Juvenil Don Bosco.\n\nSi lo recibiste, el envío de correos está funcionando.",
                function ($message) use ($email) {
                    $message->to($email)->subject('Prueba de correo · Centro Juvenil Don Bosco');
                }
            );
        } catch (\Throwable $e) {
            $this->error('No se pudo enviar: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->info("Correo enviado a {$email}. Revisa la bandeja de entrada y también la carpeta de spam.");

        return self::SUCCESS;
    }
}
