<?php
namespace App\Controllers\Api\V1 {
    class BaseApiController {
        public $response; public $request;
        public function __construct() { $this->response=new \FixtureResponse(); $this->request=new \FixtureRequest(); }
        protected function jsonError($code,$message,$details=null) { return ['code'=>$code,'message'=>$message]; }
    }
}
namespace App\Libraries {
    class ApiAuthContext { public static function actingUserId() { return \Fixture::$uid; } }
    class ProgramAccess {
        public static function eventIdForSession($sid) { return 47; }
        public static function canManageProgram($uid,$eid) { return \Fixture::$staff; }
        public static function presentationCoordinatorIds($pid) { return \Fixture::$coordinator?[7]:[]; }
    }
}
namespace App\Models {
    class UserModuleModel { public function userHasModule($uid,$module) { return \Fixture::$admin; } }
    class EventModel { public function isLocked($id) { return \Fixture::$locked; } }
    class PresentationModel { public function find($pid) { return ['SessionID'=>12,'Status'=>'active']; } }
    class AuthorModel {
        public function find($id) { return $id===1?['AuthorID'=>1,'PresentationID'=>2373]:null; }
        public function update($id,$patch) { \Fixture::$updates[]=[$id,$patch]; return true; }
    }
}
namespace Config { class Database { public static function connect($group=null) { return new \FixtureDb($group); } } }
namespace {
    class Fixture {
        public static $uid=7,$staff=false,$coordinator=false,$admin=false,$locked=false,$isAuthor=true,$updates=[],$payload=['presenter'=>true];
    }
    class FixtureResponse { public function setJSON($data) { return $data; } }
    class FixtureRequest { public function getJSON($assoc) { return Fixture::$payload; } }
    class FixtureDb {
        public function __construct(public $group) {}
        public function table($name) { return new FixtureQuery($name); }
    }
    class FixtureQuery {
        public function __construct(public $table) {}
        public function select($cols) { return $this; } public function where($key,$value) { return $this; }
        public function get() { return $this; }
        public function countAllResults() { return Fixture::$isAuthor?1:0; }
        public function getRowArray() { return $this->table==='users'?['UserID'=>7,'Active'=>1,'ContactID'=>99]:['EventManagerID'=>8]; }
    }
    $appRoot=is_dir(__DIR__.'/../../ci4-bundle/app')?__DIR__.'/../../ci4-bundle/app':__DIR__.'/../../app';
    require $appRoot.'/Controllers/Api/V1/AuthorPortalAuthorsController.php';
    function check($condition,$message) { if (!$condition) throw new RuntimeException($message); }
    $controller=new \App\Controllers\Api\V1\AuthorPortalAuthorsController();
    check($controller->updatePresenter(1)['data']['presenter']===true,'An author may designate a presenter');
    check(Fixture::$updates===[[1,['Presenter'=>1]]],'Only the one author presenter flag changes');
    Fixture::$payload=['presenter'=>false]; $controller->updatePresenter(1);
    check(Fixture::$updates[1]===[1,['Presenter'=>0]],'Removing one presenter must not remove co-presenters');
    Fixture::$isAuthor=false; Fixture::$updates=[];
    check($controller->updatePresenter(1)['code']===403,'Assistants and unrelated viewers cannot designate');
    check(!Fixture::$updates,'Denied changes never write');
    Fixture::$coordinator=true;
    check($controller->updatePresenter(1)['data']['presenter']===false,'Effective coordinators may designate');
    Fixture::$coordinator=false; Fixture::$staff=true;
    check($controller->updatePresenter(1)['data']['presenter']===false,'Event staff may designate');
    Fixture::$locked=true;
    check($controller->updatePresenter(1)['code']===423,'Closed events block non-manager changes');
    Fixture::$admin=true;
    check($controller->updatePresenter(1)['data']['presenter']===false,'Admins may manage a closed event');
    Fixture::$payload=['presenter'=>'false'];
    check($controller->updatePresenter(1)['code']===422,'Presenter designation must be a boolean');
    Fixture::$uid=null;
    check($controller->updatePresenter(1)['code']===401,'An authenticated actor is required');
    echo "Passed 11 presenter designation permission checks\n";
}
