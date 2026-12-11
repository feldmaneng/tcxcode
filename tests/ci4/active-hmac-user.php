<?php
/** Standalone active-account regression test; does not touch a live database. */
namespace CodeIgniter\Filters { interface FilterInterface {} }
namespace CodeIgniter\HTTP {
    interface RequestInterface {} interface ResponseInterface {}
    class IncomingRequest implements RequestInterface {
        public function getHeaderLine($name) { return ['X-Api-Key'=>'test','X-Timestamp'=>'1','X-Signature'=>'signed','X-Acting-User'=>'7:tester'][$name] ?? ''; }
        public function getBody() { return ''; }
        public function getMethod() { return 'GET'; }
        public function getUri() { return new class { public function getPath() { return '/api/v1/author-portal/access/me'; } }; }
    }
}
namespace App\Libraries {
    class ApiAuthContext { public static $context = null; public static function set($c) { self::$context=$c; } }
    class HmacVerifier { public static function verify(...$args) { return [true, null]; } }
}
namespace App\Models {
    class ApiClientModel {
        public function where(...$args) { return $this; }
        public function first() { return ['id'=>1,'name'=>'test','secret_encrypted'=>base64_encode('test')]; }
    }
    class UserModel { public static $user; public function find($id) { return self::$user; } }
}
namespace {
    class FakeResponse { public $status=200; public $body; public function setStatusCode($s) { $this->status=$s;return $this; } public function setJSON($b) { $this->body=$b;return $this; } }
    function service($name) { return $name==='encrypter' ? new class { public function decrypt($s) { return $s; } } : new FakeResponse(); }
    function env($name,$default=null) { return $default; }
    $app = is_dir(__DIR__.'/../../ci4-bundle/app') ? __DIR__.'/../../ci4-bundle/app' : __DIR__.'/../../app';
    require $app.'/Filters/HmacAuthFilter.php';
    function check($condition,$label) { if (!$condition) throw new \RuntimeException($label); echo "PASS: $label\n"; }
    $filter=new \App\Filters\HmacAuthFilter(); $request=new \CodeIgniter\HTTP\IncomingRequest();
    \App\Models\UserModel::$user=['UserName'=>'tester','Active'=>0];
    check($filter->before($request)->status===401,'Disabled users are rejected');
    check(\App\Libraries\ApiAuthContext::$context===null,'Disabled identities never become authorized actors');
    \App\Models\UserModel::$user=['UserName'=>'other','Active'=>1];
    check($filter->before($request)->status===401,'Renamed or mismatched identities are rejected');
    \App\Models\UserModel::$user=['UserName'=>'tester','Active'=>1];
    check($filter->before($request)===null,'Active matching identities remain supported');
    check(\App\Libraries\ApiAuthContext::$context['acting_user_id']===7,'Validated active identity is used');
}
