<?php
// phpcs:ignoreFile — Stubs für FreeScout und Laravel, nur für die Tests.

namespace App {

    use Illuminate\Database\Eloquent\Model;

    class Thread extends Model
    {
        const TYPE_CUSTOMER = 1;
        const TYPE_MESSAGE = 2;
        const TYPE_NOTE = 3;
        const TYPE_LINEITEM = 4;

        // Werte wie in FreeScout (app/Thread.php).
        const STATE_DRAFT = 1;
        const STATE_PUBLISHED = 2;

        protected $guarded = [];
        public $timestamps = false;

        public function conversation()
        {
            return $this->belongsTo(Conversation::class);
        }
    }

    class Conversation extends Model
    {
        const TYPE_EMAIL = 1;
        const TYPE_PHONE = 2;

        protected $guarded = [];
        public $timestamps = false;

        public function url()
        {
            return '/conversation/' . $this->id;
        }

        public function threads()
        {
            return $this->hasMany(Thread::class);
        }
    }

    class User extends Model
    {
        protected $guarded = [];
        public $timestamps = false;
    }

    class Option
    {
        public static $values = [];

        public static function get($name, $default = null)
        {
            return array_key_exists($name, self::$values) ? self::$values[$name] : $default;
        }

        public static function set($name, $value)
        {
            self::$values[$name] = $value;
        }
    }
}

namespace Illuminate\Routing {

    if (!class_exists(Controller::class)) {
        /**
         * Basisklasse der Controller; illuminate/routing wird nur dafür nicht
         * installiert.
         */
        abstract class Controller
        {
            public function middleware($middleware, array $options = [])
            {
            }
        }
    }
}

namespace Modules\AmeiseModule\Jobs {

    /**
     * Ersetzt den Queue-Job: die Tests prüfen, was eingereiht wird.
     */
    class ArchiveThreadsJob
    {
        public static $dispatched = [];

        public static function dispatch($conversation, $thread, $user)
        {
            self::$dispatched[] = ['thread' => $thread->id, 'user' => $user->id];
        }
    }
}

namespace GuzzleHttp {

    /**
     * Guzzle-Ersatz mit vorgegebenen Antworten; zeichnet die Aufrufe auf.
     */
    class Client
    {
        public static $responses = [];
        public static $calls = [];

        public function post($url, array $options = [])
        {
            return $this->respond('POST', $url, $options);
        }

        public function get($url, array $options = [])
        {
            return $this->respond('GET', $url, $options);
        }

        public function request($method, $url, array $options = [])
        {
            return $this->respond($method, $url, $options);
        }

        private function respond($method, $url, array $options)
        {
            self::$calls[] = ['method' => $method, 'url' => $url, 'options' => $options];
            foreach (self::$responses as $pattern => $response) {
                if (strpos($url, $pattern) !== false) {
                    if ($response instanceof \Closure) {
                        $response = $response($method, $url, $options);
                    }
                    if ($response instanceof \Throwable) {
                        throw $response;
                    }

                    return $response;
                }
            }

            throw new \RuntimeException('Keine Testantwort für ' . $method . ' ' . $url);
        }
    }

    class Response
    {
        private $status;
        private $body;
        private $headers;

        public function __construct($status, $body = '', array $headers = [])
        {
            $this->status = $status;
            $this->body = is_string($body) ? $body : json_encode($body);
            $this->headers = $headers;
        }

        public function getStatusCode()
        {
            return $this->status;
        }

        public function getBody()
        {
            return $this->body;
        }

        public function getHeaders()
        {
            return $this->headers;
        }
    }
}

namespace GuzzleHttp\Exception {

    class RequestException extends \Exception
    {
        private $response;

        public function __construct($message, $response = null)
        {
            parent::__construct($message, $response ? $response->getStatusCode() : 0);
            $this->response = $response;
        }

        public function getResponse()
        {
            return $this->response;
        }
    }

    class ClientException extends RequestException
    {
    }
}

namespace {

    use AmeiseTests\Support\TestEnvironment;

    class Helper
    {
        public static $logs = [];

        public static function log($context, $message)
        {
            self::$logs[] = [$context, $message];
        }

        public static function logException($e, $context = '')
        {
            self::$logs[] = [$context, get_class($e) . ': ' . $e->getMessage()];
        }
    }

    function storage_path($path = '')
    {
        return TestEnvironment::$storage . ($path !== '' ? '/' . ltrim($path, '/') : '');
    }

    function config($key = null, $default = null)
    {
        return array_key_exists($key, TestEnvironment::$config) ? TestEnvironment::$config[$key] : $default;
    }

    function app($abstract = null)
    {
        return $abstract === null ? TestEnvironment::$app : TestEnvironment::$app->make($abstract);
    }

    function auth()
    {
        return new class {
            public function user()
            {
                return TestEnvironment::$user;
            }
        };
    }

    /**
     * response()->json(): liefert die Daten in einem Objekt zurück, damit
     * Tests sie prüfen können.
     */
    function response()
    {
        return new class {
            public function json($data)
            {
                return (object) ['data' => $data];
            }
        };
    }

    function now()
    {
        return \Carbon\Carbon::now();
    }

    function __($text, array $replace = [])
    {
        foreach ($replace as $key => $value) {
            $text = str_replace(':' . $key, (string) $value, $text);
        }

        return $text;
    }
}
