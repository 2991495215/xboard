<?php
require $argv[1];
function admin_setting($key, $default) { return $GLOBALS['enabled']; }
class FakeCache {
    static array $store = [];
    static function forever($key,$value) { self::$store[$key] = $value; return true; }
    static function get($key,$default) { return self::$store[$key] ?? $default; }
    static function has($key) { return isset(self::$store[$key]); }
}
class FakeHttp {
    static string $body;
    static function connectTimeout($timeout) { return new self; }
    function __call($method, $args) { return $method === 'body' ? self::$body : $this; }
}
class_alias(FakeCache::class,'Illuminate\Support\Facades\Cache');
class_alias(FakeHttp::class,'Illuminate\Support\Facades\Http');
$service = new App\Services\Auth\DisposableEmailDomains;
$enabled = false;
FakeHttp::$body = implode("\n", array_map(fn($i) => "example-$i.test", range(1,1000))) . "\nEUPLOADING.COM\n";
$service->refresh();
assert($service->hasList());
assert(!$service->blocks('x@euploading.com'));
$enabled = true;
assert($service->blocks('x@SUB.EUPLOADING.COM'));
assert(!$service->blocks('x@noteuploading.com'));
assert(!$service->blocks('x@live.com'));
FakeHttp::$body = '';
try { $service->refresh(); throw new LogicException('Invalid sync accepted'); } catch (RuntimeException $e) {}
assert($service->blocks('x@euploading.com'));
echo "Disposable email check passed\n";
