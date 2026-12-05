<?php

declare(strict_types=1);

/**
 * Gets one still image from a camera. Three ways, none of them needs more than PHP itself
 * except the RTSP one, which needs an ffmpeg program on the machine that runs Symcon.
 *
 * Every fetch method returns an array:
 *   ['status' => int, 'image' => string, 'detail' => string]
 * status is the instance status the module should show: 102 fine, 201 camera not reachable,
 * 202 login refused, 203 answer is not an image, 204 ffmpeg problem.
 * detail never contains the password.
 */
final class CameraSnapshotFetcher
{
    public const OK = 102;
    public const UNREACHABLE = 201;
    public const LOGIN_REFUSED = 202;
    public const NOT_AN_IMAGE = 203;
    public const FFMPEG_PROBLEM = 204;

    public const AUTH_NONE = 0;
    public const AUTH_BASIC = 1;
    public const AUTH_DIGEST = 2;

    private const MAX_IMAGE_BYTES = 20971520;

    // Reolink answers a refused login with JSON that carries one of these codes.
    private const REOLINK_LOGIN_CODES = [-6, -7, -27];

    public static function result(int $status, string $detail = '', string $image = ''): array
    {
        return ['status' => $status, 'image' => $image, 'detail' => $detail];
    }

    public static function isJpeg(string $data): bool
    {
        return strlen($data) > 4 && substr($data, 0, 3) === "\xFF\xD8\xFF";
    }

    // ------------------------------------------------------------ URLs

    public static function isValidHost(string $host): bool
    {
        return $host !== '' && preg_match('/^[A-Za-z0-9._:\[\]-]+$/', $host) === 1;
    }

    public static function buildReolinkUrl(string $host, int $port, bool $https, int $channel, string $user, string $password, string $rs): string
    {
        return sprintf(
            '%s://%s%s/cgi-bin/api.cgi?cmd=Snap&channel=%d&rs=%s&user=%s&password=%s',
            $https ? 'https' : 'http',
            $host,
            $port > 0 ? ':' . $port : '',
            $channel,
            rawurlencode($rs),
            rawurlencode($user),
            rawurlencode($password)
        );
    }

    /** Puts the login into an RTSP address unless the address already carries one. */
    public static function buildRtspUrl(string $url, string $user, string $password): string
    {
        if ($user === '' || !preg_match('#^(rtsps?://)(.*)$#i', $url, $m)) {
            return $url;
        }
        $authority = explode('/', $m[2], 2)[0];
        if (strpos($authority, '@') !== false) {
            return $url;
        }

        return $m[1] . rawurlencode($user) . ':' . rawurlencode($password) . '@' . $m[2];
    }

    /** Removes passwords from text that may be logged or shown. */
    public static function mask(string $text, string $password = ''): string
    {
        if ($password !== '') {
            $text = str_replace([$password, rawurlencode($password), urlencode($password)], '***', $text);
        }
        $text = preg_replace('#(://)[^/@\s]*@#', '$1***@', $text) ?? $text;

        return preg_replace('/(password=)[^&\s]*/i', '$1***', $text) ?? $text;
    }

    // ------------------------------------------------------------ HTTP

    public static function fetchHttp(string $url, int $timeout, bool $verifyCertificate, int $auth, string $user, string $password): array
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return self::result(self::UNREACHABLE, 'The address must start with http:// or https://');
        }
        if (!function_exists('curl_init')) {
            return self::result(self::UNREACHABLE, 'PHP curl is not available');
        }

        $body = '';
        $tooBig = false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => max(1, $timeout),
            CURLOPT_TIMEOUT => max(1, $timeout),
            CURLOPT_SSL_VERIFYPEER => $verifyCertificate,
            CURLOPT_SSL_VERIFYHOST => $verifyCertificate ? 2 : 0,
            CURLOPT_HTTPHEADER => ['Accept: image/jpeg, */*;q=0.5'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$tooBig): int {
                $body .= $chunk;
                if (strlen($body) > self::MAX_IMAGE_BYTES) {
                    $tooBig = true;

                    return -1;
                }

                return strlen($chunk);
            },
        ]);
        if ($auth === self::AUTH_BASIC || $auth === self::AUTH_DIGEST) {
            curl_setopt($ch, CURLOPT_HTTPAUTH, $auth === self::AUTH_BASIC ? CURLAUTH_BASIC : CURLAUTH_DIGEST);
            curl_setopt($ch, CURLOPT_USERPWD, $user . ':' . $password);
        }

        curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        unset($ch); // closes the handle; curl_close() is deprecated in newer PHP

        if ($tooBig) {
            return self::result(self::NOT_AN_IMAGE, 'The answer is larger than 20 MB');
        }

        return self::interpretHttp($errno, $error, $code, $body, $password);
    }

    public static function interpretHttp(int $errno, string $error, int $code, string $body, string $password = ''): array
    {
        if ($errno !== 0) {
            $hint = in_array($errno, [35, 51, 58, 60, 77, 83], true) ? ' (for a camera with its own certificate, switch "Verify certificate" off)' : '';

            return self::result(self::UNREACHABLE, self::mask('Connection failed: ' . $error . $hint, $password));
        }
        if ($code === 401 || $code === 403) {
            return self::result(self::LOGIN_REFUSED, 'HTTP ' . $code);
        }
        if (self::isJpeg($body)) {
            return self::result(self::OK, strlen($body) . ' bytes', $body);
        }
        if ($code !== 200) {
            return self::result(self::UNREACHABLE, 'HTTP ' . $code);
        }

        $reolink = self::readReolinkError($body);
        if ($reolink !== null) {
            $status = in_array($reolink['code'], self::REOLINK_LOGIN_CODES, true)
                || preg_match('/login|user|password/i', $reolink['detail']) === 1
                ? self::LOGIN_REFUSED : self::NOT_AN_IMAGE;

            return self::result($status, sprintf('Camera answered with error %d: %s', $reolink['code'], $reolink['detail']));
        }

        return self::result(self::NOT_AN_IMAGE, 'The answer is not a JPEG image (' . strlen($body) . ' bytes)');
    }

    /** @return array{code:int,detail:string}|null */
    private static function readReolinkError(string $body): ?array
    {
        $first = ltrim($body)[0] ?? '';
        if ($first !== '[' && $first !== '{') {
            return null;
        }
        $json = json_decode($body, true);
        if (!is_array($json)) {
            return null;
        }
        $item = isset($json[0]) && is_array($json[0]) ? $json[0] : $json;
        $error = $item['error'] ?? null;
        if (!is_array($error)) {
            return null;
        }

        return ['code' => (int) ($error['rspCode'] ?? 0), 'detail' => (string) ($error['detail'] ?? '')];
    }

    // ------------------------------------------------------------ RTSP through ffmpeg

    public static function fetchRtsp(string $ffmpeg, string $url, bool $tcp, int $timeout, string $password): array
    {
        if (!function_exists('proc_open')) {
            return self::result(self::FFMPEG_PROBLEM, 'PHP proc_open is not available');
        }

        $command = [$ffmpeg, '-hide_banner', '-loglevel', 'error', '-nostdin'];
        if ($tcp) {
            array_push($command, '-rtsp_transport', 'tcp');
        }
        array_push($command, '-i', $url, '-frames:v', '1', '-an', '-f', 'image2pipe', '-c:v', 'mjpeg', '-q:v', '3', 'pipe:1');

        $run = self::run($command, $timeout);
        if ($run['started'] === false) {
            return self::result(self::FFMPEG_PROBLEM, self::mask('Could not start ' . $ffmpeg . ': ' . $run['error'], $password));
        }
        if ($run['timedOut']) {
            return self::result(self::UNREACHABLE, 'No image within ' . $timeout . ' seconds');
        }
        if (self::isJpeg($run['output'])) {
            return self::result(self::OK, strlen($run['output']) . ' bytes', $run['output']);
        }

        $message = trim(self::mask($run['error'], $password));
        $message = $message === '' ? 'no output' : substr($message, -300);
        if ($run['exitCode'] !== 0) {
            // ffmpeg started but could not read the stream: camera or login problem, not ffmpeg itself.
            $status = preg_match('/401|403|unauthori[sz]ed|forbidden/i', $message) === 1 ? self::LOGIN_REFUSED : self::UNREACHABLE;

            return self::result($status, 'ffmpeg exit ' . $run['exitCode'] . ': ' . $message);
        }

        return self::result(self::NOT_AN_IMAGE, 'ffmpeg returned no image: ' . $message);
    }

    /** First line of "ffmpeg -version", or an error text. */
    public static function ffmpegVersion(string $ffmpeg): string
    {
        $run = self::run([$ffmpeg, '-version'], 10);
        if ($run['started'] === false) {
            return 'Could not start "' . $ffmpeg . '": ' . $run['error'];
        }
        if ($run['timedOut']) {
            return '"' . $ffmpeg . '" did not answer within 10 seconds';
        }
        $line = trim(strtok($run['output'], "\r\n") ?: '');

        return $line !== '' ? $line : '"' . $ffmpeg . '" answered, but not with a version';
    }

    /**
     * Runs a program without a shell. Output goes through temporary files, because pipes of
     * child processes cannot be polled on Windows.
     *
     * @return array{started:bool,timedOut:bool,exitCode:int,output:string,error:string}
     */
    private static function run(array $command, int $timeout): array
    {
        $out = tempnam(sys_get_temp_dir(), 'camo');
        $err = tempnam(sys_get_temp_dir(), 'came');
        $result = ['started' => false, 'timedOut' => false, 'exitCode' => -1, 'output' => '', 'error' => ''];

        try {
            if ($out === false || $err === false) {
                $result['error'] = 'no temporary file';

                return $result;
            }
            $pipes = [];
            $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes);
            if (!is_resource($process)) {
                $last = error_get_last();
                $result['error'] = $last['message'] ?? 'start failed';

                return $result;
            }
            $result['started'] = true;
            if (isset($pipes[0])) {
                fclose($pipes[0]);
            }

            $deadline = microtime(true) + max(1, $timeout);
            $exit = null;
            while (true) {
                $state = proc_get_status($process);
                if (!$state['running']) {
                    $exit = (int) $state['exitcode'];
                    break;
                }
                if (microtime(true) >= $deadline) {
                    $result['timedOut'] = true;
                    proc_terminate($process, 9);
                    break;
                }
                usleep(50000);
            }
            $closed = proc_close($process);
            $result['exitCode'] = ($exit === null || $exit === -1) ? $closed : $exit;
            $result['output'] = (string) file_get_contents($out);
            $result['error'] = (string) file_get_contents($err);

            return $result;
        } finally {
            foreach ([$out, $err] as $file) {
                if (is_string($file) && is_file($file)) {
                    @unlink($file);
                }
            }
        }
    }
}
