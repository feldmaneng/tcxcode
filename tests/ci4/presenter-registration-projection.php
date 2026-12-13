<?php
namespace Config { class Database { public static function connect($group=null) { return new \ProjectionDb(); } } }
namespace {
class ProjectionFixtures {
    public static $authors=[],$guests=[],$filters=[];
}
class ProjectionDb { public function table($name) { return new ProjectionQuery($name); } }
class ProjectionQuery {
    public function __construct(public $table) {}
    public function select($value) { return $this; } public function join($table,$on,$type=null) { return $this; }
    public function groupStart() { return $this; } public function orGroupStart() { return $this; } public function groupEnd() { return $this; }
    public function where($key,$value) { ProjectionFixtures::$filters[]=[$this->table,$key,$value]; return $this; }
    public function orWhere($key,$value) { return $this; } public function whereIn($key,$values) { return $this; } public function orWhereIn($key,$values) { return $this; }
    public function orderBy($column,$direction) { return $this; } public function limit($count) { return $this; } public function get() { return $this; }
    public function getResultArray() { return $this->table==='authors a'?ProjectionFixtures::$authors:ProjectionFixtures::$guests; }
}
$appRoot=is_dir(__DIR__.'/../../ci4-bundle/app')?__DIR__.'/../../ci4-bundle/app':__DIR__.'/../../app';
require $appRoot.'/Libraries/PresenterRegistration.php';
function check($value,$message) { if (!$value) throw new RuntimeException($message); }
$event=['EventID'=>47,'Name'=>'TestConX','Year'=>2027];
ProjectionFixtures::$authors=[['AuthorID'=>'1','PresentationID'=>'2373','Presenter'=>'1','ContactID'=>'99','Email'=>'New@Example.com','SessionID'=>'12'], ['AuthorID'=>'2','PresentationID'=>'2373','Presenter'=>'1','ContactID'=>'100','Email'=>'sam@example.com','SessionID'=>'12']];
ProjectionFixtures::$guests=[['GuestID'=>'8383','ContactID'=>'99','Email'=>'old@example.com','Type'=>'Professional','ConfirmationStatus'=>'confirmed','RegistrationOrderID'=>null,'RegistrationOrderAttendeeID'=>null],['GuestID'=>'8384','ContactID'=>'100','Email'=>'sam@example.com','Type'=>'EXPO','ConfirmationStatus'=>'pending','RegistrationOrderID'=>null,'RegistrationOrderAttendeeID'=>null]];
$rows=\App\Libraries\PresenterRegistration::forEvent($event,2373);
check($rows[0]['authorId']===1 && $rows[0]['presenter']===true,'Normalize IDs and preserve multiple presenter flags');
check($rows[0]['badge']===8383 && $rows[0]['state']==='registered','Match stable ContactID after an email change');
check($rows[0]['registrationType']==='Professional','Professional registration type is returned');
check($rows[1]['presenter']===true && $rows[1]['state']==='pending','A second presenter with incomplete confirmation stays pending');
check($rows[1]['registrationType']==='EXPO','Non-Professional type must not be disguised as Professional');
check(in_array(['guests g','l.EventID',47],ProjectionFixtures::$filters,true),'Guest lookup must be event scoped');
check(in_array(['guests g','g.DeletedAt',null],ProjectionFixtures::$filters,true),'Removed guests must not qualify');
ProjectionFixtures::$guests=[];
check(\App\Libraries\PresenterRegistration::forEvent($event,2373)[0]['state']==='not_registered','Missing active registration stays unregistered');
check(\App\Libraries\PresenterRegistration::forEvent($event,null,'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa')===[],'An unrelated order never updates presentations');
echo "Passed 9 presenter registration projection checks\n";
}
