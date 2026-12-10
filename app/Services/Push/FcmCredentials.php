<?php

namespace App\Services\Push;

use Google\Auth\Credentials\ServiceAccountCredentials;
use Google\Auth\HttpHandler\HttpHandlerFactory;
use GuzzleHttp\Client;
use Throwable;

class FcmCredentials
{
    /** @return array{project: string, access: string} */
    public function authorize(): array
    {
        $path = config('services.fcm.credentials');
        if (! is_string($path) || ! is_file($path) || ! is_readable($path)) {
            throw new FcmConfigurationException('Revisa FCM_CREDENTIALS y los permisos de lectura del JSON.');
        }

        $key = json_decode((string) file_get_contents($path), true);
        if (($key['type'] ?? '') !== 'service_account'
            || ! preg_match('/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/D', $key['project_id'] ?? '')
            || empty($key['private_key']) || empty($key['client_email'])
            || ($key['token_uri'] ?? '') !== 'https://oauth2.googleapis.com/token') {
            throw new FcmConfigurationException('Se requiere el JSON de una cuenta de servicio del proyecto Firebase.');
        }

        try {
            $credentials = new ServiceAccountCredentials(
                ['https://www.googleapis.com/auth/firebase.messaging'], $key
            );
            $handler = HttpHandlerFactory::build(new Client([
                'connect_timeout' => 5, 'timeout' => 15, 'allow_redirects' => false,
            ]));
            $oauth = $credentials->fetchAuthToken($handler);
        } catch (Throwable) {
            throw new FcmConfigurationException('Falló OAuth de Google. Revisa la credencial, el reloj, Internet y los certificados TLS.');
        }
        if (empty($oauth['access_token'])) {
            throw new FcmConfigurationException('Google no devolvió un token OAuth.');
        }

        return ['project' => $key['project_id'], 'access' => $oauth['access_token']];
    }
}
