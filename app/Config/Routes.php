<?php

namespace Config;

// Create a new instance of our RouteCollection class.
$routes = Services::routes();

/*
 * --------------------------------------------------------------------
 * Router Setup
 * --------------------------------------------------------------------
 */
$routes->setDefaultNamespace('App\Controllers');
$routes->setDefaultController('Home');
$routes->setDefaultMethod('index');
$routes->setTranslateURIDashes(false);
$routes->set404Override();
// The Auto Routing (Legacy) is very dangerous. It is easy to create vulnerable apps
// where controller filters or CSRF protection are bypassed.
// If you don't want to define all routes, please use the Auto Routing (Improved).
// Set `$autoRoutesImproved` to true in `app/Config/Feature.php` and set the following to true.
$routes->setAutoRoute(false); 

/*
 * --------------------------------------------------------------------
 * Route Definitions
 * --------------------------------------------------------------------
 */

// We get a performance increase by specifying the default
// route since we don't have to scan directories.
//$routes->get('/', 'Home::index');
//$routes->get('pages', 'Pages::index');
//$routes->get('pages', [Pages::class, 'index']);
//$routes->get('(:segment)', [Pages::class, 'view']);

$routes->get('/viewviewtest', 'viewviewtest::index');          
$routes->post('/viewviewtest', 'viewviewtest::index');

$routes->get('/', 'Main::index');

$routes->get('uploadevent', 'uploadevent::index');          // Add this line.
$routes->post('uploadevent/uploadevent', 'uploadevent::uploadevent'); // Add this line.

$routes->get('logout', 'Main::logout');

$routes->post('main', 'Main::login_action');

$routes->get('database', 'Database::index');
$routes->get('/database/contacts', 'Database::contacts');
$routes->post('/database/contacts', 'Database::contacts');
$routes->get('/database/companies', 'Database::companies');
$routes->post('/database/companies', 'Database::companies');

$routes->get('/mailinglist', 'Mailinglist::index');          
$routes->post('/mailinglist', 'Mailinglist::index');

$routes->get('mailinglist/preview_Guest_to_Main', 'Mailinglist::preview_Guest_to_Main');          
$routes->post('mailinglist/preview_Guest_to_Main', 'Mailinglist::preview_Guest_to_Main');

$routes->get('mailinglist/update_Guest_to_Main', 'Mailinglist::update_Guest_to_Main');          
$routes->post('mailinglist/update_Guest_to_Main', 'Mailinglist::update_Guest_to_Main');



$routes->get('mailinglist/check_add_to_attendance', 'Mailinglist::check_add_to_attendance');          
$routes->post('mailinglist/check_add_to_attendance', 'Mailinglist::check_add_to_attendance');

$routes->get('mailinglist/add_to_attendance', 'Mailinglist::add_to_attendance');          
$routes->post('mailinglist/add_to_attendance', 'Mailinglist::add_to_attendance');




$routes->get('mailinglist/testcontacts', 'Mailinglist::testcontacts');          
$routes->post('mailinglist/testcontacts', 'Mailinglist::testcontacts');



$routes->get('/mailinglist/write_mailchimp_with_Chinese', 'Mailinglist::write_mailchimp_with_Chinese');          
$routes->post('/mailinglist/write_mailchimp_with_Chinese', 'Mailinglist::write_mailchimp_with_Chinese');


$routes->get('/mailinglist/write_mailchimp_no_Chinese', 'Mailinglist::write_mailchimp_no_Chinese');          
$routes->post('/mailinglist/write_mailchimp_no_Chinese', 'Mailinglist::write_mailchimp_no_Chinese');



$routes->get('directory', 'ExhibitorDirectory::form_show');
$routes->post('directory', 'ExhibitorDirectory::data_submitted');
$routes->post('upload/do_upload', 'Upload::do_upload');

$routes->get('/expo', 'Expo::index');          
$routes->post('/expo', 'Expo::index');

$routes->get('/expo/list_expo_entries_mesa', 'Expo::list_expo_entries_mesa');
$routes->get('/badge', 'Badgemesa::index');          
$routes->post('/badge', 'Badgemesa::index');
$routes->get('/badgemesa/BadgesMesaBlankProfessional', 'Badgemesa::BadgesMesaBlankProfessional');          
$routes->post('/badgemesa/BadgesMesaBlankProfessional', 'Badgemesa::BadgesMesaBlankProfessional');
$routes->get('/badgemesa/Blankbadge', 'Badgemesa::Blankbadge');          
$routes->post('/badgemesa/Blankbadge', 'Badgemesa::Blankbadge');

$routes->get('/badgemesa/clearprint', 'Badgemesa::clearprint');          
$routes->post('/badgemesa/clearprint', 'Badgemesa::clearprint');

$routes->get('/badgemesa/YesPrint', 'Badgemesa::YesPrint');          
$routes->post('/badgemesa/YesPrint', 'Badgemesa::YesPrint');

$routes->get('/badgemesa/BadgestinymlProfessional', 'Badgemesa::BadgestinymlProfessional');          
$routes->post('/badgemesa/BadgestinymlProfessional', 'Badgemesa::BadgestinymlProfessional');



$routes->get('/badgemesa/BadgesEMEAAttendee', 'Badgemesa::BadgesEMEAAttendee');          
$routes->post('/badgemesa/BadgesEMEAAttendee', 'Badgemesa::BadgesEMEAAttendee');

$routes->get('/badgemesa/BadgesMesaProfessional', 'Badgemesa::BadgesMesaProfessional');          
$routes->post('/badgemesa/BadgesMesaProfessional', 'Badgemesa::BadgesMesaProfessional');

$routes->get('badgemesa/BadgesMesaBlankExhibitor', 'Badgemesa::BadgesMesaBlankExhibitor');          
$routes->post('badgemesa/BadgesMesaBlankExhibitor', 'Badgemesa::BadgesMesaBlankExhibitor');

$routes->get('/badgemesa/BadgesMesaBlankEXPO', 'Badgemesa::BadgesMesaBlankEXPO');          
$routes->post('/badgemesa/BadgesMesaBlankEXPO', 'Badgemesa::BadgesMesaBlankEXPO');

$routes->get('/badgemesa/BadgesMesaExhibitor', 'Badgemesa::BadgesMesaExhibitor');          
$routes->post('/badgemesa/BadgesMesaExhibitor', 'Badgemesa::BadgesMesaExhibitor');

$routes->get('/badgemesa/Korea', 'Badgemesa::Korea');          
$routes->post('/badgemesa/Korea', 'Badgemesa::Korea');

$routes->get('/badgemesa/China', 'Badgemesa::China');          
$routes->post('/badgemesa/China', 'Badgemesa::China');

$routes->get('/badgemesa/EXPOBADGE', 'Badgemesa::EXPOBADGE');          
$routes->post('/badgemesa/EXPOBADGE', 'Badgemesa::EXPOBADGE');


$routes->get('/badgemesa/BadgesMesaEXPOONLY', 'Badgemesa::BadgesMesaEXPOONLY');          
$routes->post('/badgemesa/BadgesMesaEXPOONLY', 'Badgemesa::BadgesMesaEXPOONLY');

$routes->get('/badgemesa/TestConXsingle/(:num)', 'Badgemesa::TestConXsingle');          
$routes->post('/badgemesa/TestConXsingle/(:num)', 'Badgemesa::TestConXsingle');

$routes->get('/Guest/TestConXsingle/(:num)', 'Guest::TestConXsingle');       
$routes->post('/Guest/TestConXsingle/(:num)', 'Guest::TestConXsingle');

$routes->get('/Guest/multigrid', 'Guest::multigrid');       
$routes->post('/Guest/multigrid', 'Guest::multigrid');

$routes->get('/Guest/testgrid1', 'Guest::testgrid1');       
$routes->post('/Guest/testgrid1', 'Guest::testgrid1');

$routes->get('/Guest/testgrid2', 'Guest::testgrid2');       
$routes->post('/Guest/testgrid2', 'Guest::testgrid2');

$routes->get('/D2000/moveD2000', 'D2000::moveD2000');       
$routes->post('/D2000/moveD2000', 'D2000::moveD2000');

$routes->get('/Dtwomil/moveDtwomilone', 'Dtwomil::moveDtwomilone');       
$routes->post('/Dtwomil/moveDtwomilone', 'Dtwomil::moveDtwomilone');

$routes->get('/Dtwomil/moveDtwomiltwo', 'Dtwomil::moveDtwomiltwo');       
$routes->post('/Dtwomil/moveDtwomiltwo', 'Dtwomil::moveDtwomiltwo');

$routes->get('/Dtwomil/moveDtwomilthree', 'Dtwomil::moveDtwomilthree');       
$routes->post('/Dtwomil/moveDtwomilthree', 'Dtwomil::moveDtwomilthree');

$routes->get('/Dtwomil/moveDtwomilfour', 'Dtwomil::moveDtwomilfour');       
$routes->post('/Dtwomil/moveDtwomilfour', 'Dtwomil::moveDtwomilfour');

$routes->get('/Dtwomil/moveDtwomilfive', 'Dtwomil::moveDtwomilfive');       
$routes->post('/Dtwomil/moveDtwomilfive', 'Dtwomil::moveDtwomilfive');

$routes->get('/Dtwomil/moveDtwomilsix', 'Dtwomil::moveDtwomilsix');       
$routes->post('/Dtwomil/moveDtwomilsix', 'Dtwomil::moveDtwomilsix');

$routes->get('/Dtwomil/moveDtwomilseven', 'Dtwomil::moveDtwomilseven');       
$routes->post('/Dtwomil/moveDtwomilseven', 'Dtwomil::moveDtwomilseven');

$routes->get('/Dtwomil/moveDtwomileight', 'Dtwomil::moveDtwomileight');       
$routes->post('/Dtwomil/moveDtwomileight', 'Dtwomil::moveDtwomileight');

$routes->get('/Dtwomil/moveDtwomilnine', 'Dtwomil::moveDtwomilnine');       
$routes->post('/Dtwomil/moveDtwomilnine', 'Dtwomil::moveDtwomilnine');

$routes->get('/Dtwomil/moveDtwomil', 'Dtwomil::moveDtwomil');       
$routes->post('/Dtwomil/moveDtwomil', 'Dtwomil::moveDtwomil');

$routes->get('/Dtwomil', 'Dtwomil::index');       
$routes->post('/Dtwomil', 'Dtwomil::index');

$routes->get('/badgemesa/testconxguests', 'Badgemesa::testconxguests');          
$routes->post('/badgemesa/testconxguests', 'Badgemesa::testconxguests');

$routes->get('/badgemesa/Badgenumber', 'Badgemesa::Badgenumber');          
$routes->post('/badgemesa/Badgenumber', 'Badgemesa::Badgenumber');


$routes->get('/badgemesa/Related', 'Badgemesa::Related');          
$routes->post('/badgemesa/Related', 'Badgemesa::Related');


$routes->get('/badgetest', 'Badgemesatest::index');          
$routes->post('/badgetest', 'Badgemesatest::index');

$routes->get('/badgemesatest/test', 'Badgemesatest::test');          
$routes->post('/badgemesatest/test', 'Badgemesatest::test');



$routes->get('/testtcpdf', 'Badges\Tcpdfexample');        
$routes->post('/testtcpdf', 'Badges\Tcpdfexample');

$routes->get('/mypdf', 'mypdf::index');          
$routes->post('/mypdf', 'mypdf::index');

$routes->get('/mypdf2', 'Mypdf2');          
$routes->post('/mypdf2', 'Mypdf2');

$routes->get('/certificates', 'Certificate::index');          
$routes->post('/certificates', 'Certificate::index');



$routes->get('/Certificate/CertificatesGeneralKorea', 'Certificate::CertificatesGeneralKorea');          
$routes->post('/Certificate/CertificatesGeneralKorea', 'Certificate::CertificatesGeneralKorea');

$routes->get('/Certificate/CertificatesGeneralChina', 'Certificate::CertificatesGeneralChina');          
$routes->post('/Certificate/CertificatesGeneralChina', 'Certificate::CertificatesGeneralChina');

$routes->get('/Certificate/CertificatesGeneralMesa', 'Certificate::CertificatesGeneralMesa');          
$routes->post('/Certificate/CertificatesGeneralMesa', 'Certificate::CertificatesGeneralMesa');

$routes->get('/Certificate/Certificates', 'Certificate::Certificates');          
$routes->post('/Certificate/Certificates', 'Certificate::Certificates');

$routes->get('/uploadtest', 'Uploadtest::index');          
$routes->post('/Uploadtest/upload', 'Uploadtest::upload'); 

$routes->get('/print', 'PrintBadge::index');
$routes->post('/PrintBadge/print', 'PrintBadge::print');

$routes->get('/print', 'PrintBadge::index');
$routes->post('/PrintBadge/print', 'PrintBadge::print');
$routes->get('/PrintBadge/printpreview', 'PrintBadge::printpreview');
$routes->post('/PrintBadge/printpreview', 'PrintBadge::printpreview');

$routes->get('/PrintBadge/printpreviewchina', 'PrintBadge::printpreviewchina');
$routes->post('/PrintBadge/printpreviewchina', 'PrintBadge::printpreviewchina');

$routes->get('/PrintBadge/korea', 'PrintBadge::korea');
$routes->post('/PrintBadge/korea', 'PrintBadge::korea');
$routes->get('/PrintBadge/china', 'PrintBadge::china');
$routes->post('/PrintBadge/china', 'PrintBadge::china');

$routes->get('/PrintBadge/printchina', 'PrintBadge::printchina');
$routes->post('/PrintBadge/printchina', 'PrintBadge::printchina');

$routes->get('/PrintBadge/printkorea', 'PrintBadge::printkorea');
$routes->post('/PrintBadge/printkorea', 'PrintBadge::printkorea');

$routes->get('/PrintBadge/printgeneral', 'PrintBadge::printgeneral');
$routes->post('/PrintBadge/printgeneral', 'PrintBadge::printgeneral');



/* $routes->get('/Smember2', 'S2_match_db::index');  
$routes->post('/Smember2', 'S2_match_db::index');   */      

$routes->get('/Smember', 'Smember::index');  
$routes->post('/Smember', 'Smember::index');  

$routes->get('/smember/crosscheck_users1', 'Smember::crosscheck_users1');  
$routes->post('/smember/crosscheck_users1', 'Smember::crosscheck_users1');  

$routes->get('/smember/crosscheck_users500', 'Smember::crosscheck_users500');  
$routes->post('/smember/crosscheck_users500', 'Smember::crosscheck_users500');  

$routes->get('/smember/crosscheck_users1000', 'Smember::crosscheck_users1000');  
$routes->post('/smember/crosscheck_users1000', 'Smember::crosscheck_users1000');  

$routes->get('/smember/crosscheck_users1500', 'Smember::crosscheck_users1500');  
$routes->post('/smember/crosscheck_users1500', 'Smember::crosscheck_users1500');

$routes->get('/smember/crosscheck_users2000', 'Smember::crosscheck_users2000');  
$routes->post('/smember/crosscheck_users2000', 'Smember::crosscheck_users2000');  

$routes->get('/smember/crosscheck_users2500', 'Smember::crosscheck_users2500');  
$routes->post('/smember/crosscheck_users2500', 'Smember::crosscheck_users2500');

$routes->get('/smember/crosscheck_users3000', 'Smember::crosscheck_users3000');  
$routes->post('/smember/crosscheck_users3000', 'Smember::crosscheck_users3000');

$routes->get('/smember/crosscheck_users3500', 'Smember::crosscheck_users3500');  
$routes->post('/smember/crosscheck_users3500', 'Smember::crosscheck_users3500');

$routes->get('/smember/crosscheck_users4000', 'Smember::crosscheck_users4000');  
$routes->post('/smember/crosscheck_users4000', 'Smember::crosscheck_users4000'); 

$routes->get('/smember/crosscheck_users4500', 'Smember::crosscheck_users4500');  
$routes->post('/smember/crosscheck_users4500', 'Smember::crosscheck_users4500');

$routes->get('/smember/crosscheck_users5000', 'Smember::crosscheck_users5000');  
$routes->post('/smember/crosscheck_users5000', 'Smember::crosscheck_users5000');   

$routes->get('/smember/crosscheck_users5500', 'Smember::crosscheck_users5500');  
$routes->post('/smember/crosscheck_users5500', 'Smember::crosscheck_users5500');

$routes->get('/smember/crosscheck_users6000', 'Smember::crosscheck_users6000');  
$routes->post('/smember/crosscheck_users6000', 'Smember::crosscheck_users6000');

$routes->get('/smember/crosscheck_users5500', 'Smember::crosscheck_users5500');  
$routes->post('/smember/crosscheck_users5500', 'Smember::crosscheck_users5500');

$routes->get('/smember/crosscheck_users6000', 'Smember::crosscheck_users6000');  
$routes->post('/smember/crosscheck_users6000', 'Smember::crosscheck_users6000');

$routes->get('/smember/crosscheck_users6500', 'Smember::crosscheck_users6500');  
$routes->post('/smember/crosscheck_users6500', 'Smember::crosscheck_users6500');

$routes->get('/smember/crosscheck_users7000', 'Smember::crosscheck_users7000');  
$routes->post('/smember/crosscheck_users7000', 'Smember::crosscheck_users7000');

$routes->get('/smember/crosscheck_users7500', 'Smember::crosscheck_users7500');  
$routes->post('/smember/crosscheck_users7500', 'Smember::crosscheck_users7500');

$routes->get('/smember/crosscheck_users8000', 'Smember::crosscheck_users8000');  
$routes->post('/smember/crosscheck_users8000', 'Smember::crosscheck_users8000');

$routes->get('/smember/crosscheck_users8500', 'Smember::crosscheck_users8500');  
$routes->post('/smember/crosscheck_users8500', 'Smember::crosscheck_users8500');

$routes->get('/smember/crosscheck_users9000', 'Smember::crosscheck_users9000');  
$routes->post('/smember/crosscheck_users9000', 'Smember::crosscheck_users9000');

$routes->get('/smember/crosscheck_users9500', 'Smember::crosscheck_users9500');  
$routes->post('/smember/crosscheck_users9500', 'Smember::crosscheck_users9500');

$routes->get('/smember/crosscheck_users10000', 'Smember::crosscheck_users10000');  
$routes->post('/smember/crosscheck_users10000', 'Smember::crosscheck_users10000');



$routes->get('/smember/show_user', 'Smember::show_user');  
$routes->post('/smember/show_user', 'Smember::show_user');  

$routes->get('/smember/find_user_list', 'Smember::find_user_list');  
$routes->post('/smember/find_user_list', 'Smember::find_user_list');  

$routes->get('/contactsID/findID', 'contactsID::findID');  
$routes->post('/contactsID/findID', 'contactsID::findID'); 

$routes->get('/contactsID/lookup', 'contactsID::lookup');  
$routes->post('/contactsID/lookup', 'contactsID::lookup');


$routes->get('/smember/reset_mesa_all', 'Smember::reset_mesa_all');  
$routes->post('/smember/reset_mesa_all', 'Smember::reset_mesa_all');  

$routes->get('/smember/reset_china_all', 'Smember::reset_china_all');  
$routes->post('/smember/reset_china_all', 'Smember::reset_china_all'); 


$routes->get('/smember/set_china_users', 'Smember::set_china_users');  
$routes->post('/smember/set_china_users', 'Smember::set_china_users'); 

 
$routes->get('/smember/set_mesa_users', 'Smember::set_mesa_users');  
$routes->post('/smember/set_mesa_users', 'Smember::set_mesa_users'); 

$routes->get('/smember/preview_add_to_database', 'Smember::preview_add_to_database');  
$routes->post('/smember/preview_add_to_database', 'Smember::preview_add_to_database'); 

$routes->get('/smember/preview_add_to_database2', 'Smember::preview_add_to_database2');  
$routes->post('/smember/preview_add_to_database2', 'Smember::preview_add_to_database2'); 

$routes->get('/smember/add_to_database', 'Smember::add_to_database');  
$routes->post('/smember/add_to_database', 'Smember::add_to_database'); 

$routes->get('/smember/write_mailchimp_with_Chinese', 'Smember::write_mailchimp_with_Chinese');  
$routes->post('/smember/write_mailchimp_with_Chinese', 'Smember::write_mailchimp_with_Chinese'); 


$routes->get('/smember/set_korea_users', 'Smember::set_korea_users');  
$routes->post('/smember/set_korea_users', 'Smember::set_korea_users');  

$routes->get('/smember/crosscheck_users_all', 'Smember::crosscheck_users_all');  
$routes->post('/smember/crosscheck_users_all', 'Smember::crosscheck_users_all');  

$routes->get('/smember/recheck_crosscheck_all', 'Smember::recheck_crosscheck_all');  
$routes->post('/smember/recheck_crosscheck_all', 'Smember::recheck_crosscheck_all');  


$routes->get('/Filter_name', 'Filter_name::index');
$routes->post('/Filter_name', 'Filter_name::index');

$routes->get('/Filter_name/filter', 'Filter_name::filter');
$routes->post('/Filter_name/filter', 'Filter_name::filter');

$routes->get('/testprintform', 'testprintform::index');
$routes->post('/testprintform', 'testprintform::index');
$routes->get('testprintform/checkuser', 'testprintform::checkuser');
$routes->post('testprintform/checkuser', 'testprintform::checkuser');


$routes->get('/expo/contact', 'Expo::contact1337');          
$routes->post('/expo/contact', 'Expo::contact1337');
$routes->get('/Expo/duplicate', 'Expo::duplicate');          
$routes->post('/Expo/duplicate', 'Expo::duplicate');

$routes->get('/expo/list_expo_entries_mesa', 'Expo::list_expo_entries_mesa'); 
$routes->get('/expo/list_expo_entries_suzhou', 'Expo::list_expo_entries_suzhou'); 
$routes->get('/expo/list_expo_entries_shenzhen', 'Expo::list_expo_entries_shenzhen'); 
$routes->get('/expo/list_expo_entries_shanghai', 'Expo::list_expo_entries_shanghai');
$routes->get('/expo/list_expo_entries_korea', 'Expo::list_expo_entries_korea');

$routes->get('/expo/list_expo_entries_china', 'Expo::list_expo_entries_china'); 

$routes->get('/presentations', 'Presentations::index');
$routes->post('/presentations', 'Presentations::index');

$routes->get('/presentations/general', 'Presentations::general');
$routes->post('/presentations/general', 'Presentations::general');

$routes->get('/presentations/mesa', 'Presentations::mesa');
$routes->post('/presentations/mesa', 'Presentations::mesa');

$routes->get('/presentations/china', 'Presentations::china');
$routes->post('/presentations/china', 'Presentations::china');

$routes->get('/presentations/korea', 'Presentations::korea');
$routes->post('/presentations/korea', 'Presentations::korea');

$routes->get('/presentations/authors', 'Presentations::authors');
$routes->post('/presentations/authors', 'Presentations::authors');

$routes->get('/presentations/attendance', 'Presentations::attendance');
$routes->post('/presentations/attendance', 'Presentations::attendance');

$routes->get('/Asiaguestchinese/company123', 'Asiaguestchinese::company123');
$routes->post('/Asiaguestchinese/company123', 'Asiaguestchinese::company123');

$routes->get('/Asiaguestchinese/multigrid', 'Asiaguestchinese::multigrid');
$routes->post('/Asiaguestchinese/multigrid', 'Asiaguestchinese::multigrid');

$routes->get('/Asiaguestchinese/contact585442', 'Asiaguestchinese::contact585442');
$routes->post('/Asiaguestchinese/contact585442', 'Asiaguestchinese::contact585442');

$routes->get('/Asiaguestchinese/guest_list/?id=(:any)', 'Asiaguestchinese::guest_list');
$routes->post('/Asiaguestchinese/guest_list/?id=(:any)', 'Asiaguestchinese::guest_list');

$routes->get('/Asiaguestchinese/guest_list', 'Asiaguestchinese::guest_list');
$routes->post('/Asiaguestchinese/guest_list', 'Asiaguestchinese::guest_list');

$routes->get('/Asiaguestchinese/guest_list2', 'Asiaguestchinese::guest_list2');
$routes->post('/Asiaguestchinese/guest_list2', 'Asiaguestchinese::guest_list2');

$routes->get('/Chinaguest/guest_list/?id=(:any)', 'Chinaguest::guest_list');
$routes->post('/Chinaguest/guest_list/?id=(:any)', 'Chinaguest::guest_list');

$routes->get('/Chinaguest/guest_list', 'Chinaguest::guest_list');
$routes->post('/Chinaguest/guest_list', 'Chinaguest::guest_list');

$routes->get('/Guest/guest_list/?id=(:any)', 'Guest::guest_list');
$routes->post('/Guest/guest_list/?id=(:any)', 'Guest::guest_list');

/* $routes->get('/Guest2/guest_list/?id=(:any)', 'Guest2::guest_list');
$routes->post('/Guest2/guest_list/?id=(:any)', 'Guest2::guest_list');

$routes->get('/Guest2/guest_list', 'Guest2::guest_list');
$routes->post('/Guest2/guest_list', 'Guest2::guest_list'); */

$routes->get('/Guest/guest_list', 'Guest::guest_list');
$routes->post('/Guest/guest_list', 'Guest::guest_list');

$routes->get('/Guest/companychina34556672', 'Guest::companychina34556672');
$routes->post('/Guest/companychina34556672', 'Guest::companychina34556672');

$routes->get('/Guest/companykorea2346878438', 'Guest::companykorea2346878438');
$routes->post('/Guest/companykorea2346878438', 'Guest::companykorea2346878438');

$routes->get('/Guest/Chinastats', 'Guest::stats397927');
$routes->post('/Guest/Chinastats', 'Guest::stats397927');

$routes->get('/Guest/Koreastats', 'Guest::statsk397927');
$routes->post('/Guest/Koreastats', 'Guest::statsk397927');

$routes->get('/Guest/Guestcrudchina', 'Guest::Guestcrudchina');
$routes->post('/Guest/Guestcrudchina', 'Guest::Guestcrudchina');

$routes->get('/Guest/Guestcrudkorea', 'Guest::Guestcrudkorea');
$routes->post('/Guest/Guestcrudkorea', 'Guest::Guestcrudkorea');

$routes->get('/Guest/statsraw', 'Guest::stats397927raw');
$routes->post('/Guest/statsraw', 'Guest::stats397927raw');


$routes->get('/Koreaguest/guest_list', 'Koreaguest::guest_list');
$routes->post('/Koreaguest/guest_list', 'Koreaguest::guest_list');

$routes->get('/Asiaguestchinese/guest_listtest', 'Asiaguestchinese::guest_listtest');
$routes->post('/Asiaguestchinese/guest_listtest', 'Asiaguestchinese::guest_listtest');

$routes->get('/Asiaguestchinese/guest_listtest2', 'Asiaguestchinese::guest_listtest2');
$routes->post('/Asiaguestchinese/guest_listtest2', 'Asiaguestchinese::guest_listtest2');

$routes->get('/ViewTest', 'ViewTest::index');  
$routes->post('/ViewTest', 'ViewTest::index');  

$routes->get('/Check', 'ContactCheck::check');  
$routes->post('/Check', 'ContactCheck::check');
$routes->post('ContactCheck/do_upload', 'ContactCheck::do_upload');

$routes->get('/AuthorCheck', 'Authorpopulate::check');  
$routes->post('/AuthorCheck', 'Authorpopulate::check');
$routes->post('Authorpopulate/do_upload', 'Authorpopulate::do_upload');

$routes->get('/EXPOpopulate', 'EXPOpopulate::check');  
$routes->post('/EXPOpopulate', 'EXPOpopulate::check');
$routes->post('EXPOpopulate/populate', 'EXPOpopulate::populate');

$routes->get('/EXPOpopulate/getsecretkey', 'EXPOpopulate::getsecretkey');  
$routes->post('/EXPOpopulate/getsecretkey', 'EXPOpopulate::getsecretkey');

$routes->get('/Generalform', 'Generalform::index');  
$routes->post('/Generalform', 'Generalform::index'); 

$routes->get('/Generalform/certs', 'Generalform::certs');  
$routes->post('/Generalform/certs', 'Generalform::certs');

$routes->get('/GeneralCert', 'GeneralCert::index');  
$routes->post('/GeneralCert', 'GeneralCert::index'); 

$routes->get('/GeneralCert/certificates', 'GeneralCert::certificates');  
$routes->post('/GeneralCert/certificates', 'GeneralCert::certificates');  

$routes->get('/Jotformpost', 'Jotformpost::postguest');  
$routes->post('/Jotformpost', 'Jotformpost::postguest');  

$routes->get('/emailcheck', 'emailcheck::index');  
$routes->post('/emailcheck', 'emailcheck::index'); 

$routes->get('/emailcheck/emailcheck', 'emailcheck::emailcheck');  
$routes->post('/emailcheck/emailcheck', 'emailcheck::emailcheck');

$routes->get('/test/testarray', 'test::testarray');  
$routes->post('/test/testarray', 'test::testarray');

// Merged CI4 routes — add these inside your existing app/Config/Routes.php
// (do not replace the whole file).
//
// Combines:
//  - Auth endpoints (HMAC service-key authenticated, used by the TanStack frontend
//    for password / TOTP / passkey / change-password / security-status)
//  - Contacts API (HMAC or JWT via the apiAuth filter)

$routes->group('api/v1', ['namespace' => 'App\Controllers\Api\V1'], function ($routes) {

    // ---------------------------------------------------------------------
    // Public auth endpoints (CORS only — JWT login/refresh)
    // ---------------------------------------------------------------------
    $routes->post('auth/login',     'AuthController::login',   ['filter' => 'cors']);
    $routes->post('auth/refresh',   'AuthController::refresh', ['filter' => 'cors']);
    $routes->options('auth/(:any)', 'AuthController::options', ['filter' => 'cors']);

    // ---------------------------------------------------------------------
    // Service-key authenticated auth endpoints (HMAC)
    // Used by the TanStack frontend for TOTP, passkeys, password change, etc.
    // ---------------------------------------------------------------------
    $routes->group('auth', ['filter' => ['cors', 'apiAuth']], function ($routes) {
        // TOTP
        $routes->post('totp/verify',                 'AuthController::totpVerify');
        $routes->post('totp/setup',                  'AuthController::totpSetup');
        $routes->post('totp/get-secret',             'AuthController::totpGetSecret');
        $routes->post('totp/remove',                 'AuthController::totpRemove');

        // Passkey / WebAuthn
        $routes->post('passkey/store-challenge',     'AuthController::passkeyStoreChallenge');
        $routes->post('passkey/get-challenge',       'AuthController::passkeyGetChallenge');
        $routes->post('passkey/register-verify',     'AuthController::passkeyRegisterVerify');
        $routes->post('passkey/get-credentials',     'AuthController::passkeyGetCredentials');
        $routes->post('passkey/auth-verify',         'AuthController::passkeyAuthVerify');
        $routes->post('passkey/update-counter',      'AuthController::passkeyUpdateCounter');

        // Account
        $routes->post('change-password',             'AuthController::changePassword');
        $routes->post('step-up',                     'AuthController::stepUp');
        $routes->post('security-status',             'AuthController::securityStatus');

        // WordPress / s2Member SSO token exchange (called by TanStack server)
        $routes->post('wp-sso/exchange',             'WpSsoController::exchange');
    });

    // ---------------------------------------------------------------------
    // Protected resources: HMAC OR JWT
    // (apiAuth tries HMAC first, then falls back to JWT)
    // ---------------------------------------------------------------------
    $routes->group('contacts', ['filter' => ['cors', 'throttle', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('/',          'ContactsController::index');
        $routes->get('wp-lookup',     'ContactsController::wpLookup');
        $routes->get('wp-duplicates', 'ContactsController::wpDuplicates');
        $routes->post('merge',        'ContactsController::merge');
        $routes->get('(:num)/relations', 'ContactsController::relations/$1');
        $routes->get('(:num)',     'ContactsController::show/$1');
        $routes->post('/',         'ContactsController::create');
        $routes->put('(:num)',     'ContactsController::update/$1');
        $routes->delete('(:num)',  'ContactsController::delete/$1');
        $routes->options('(:any)', 'ContactsController::options', ['filter' => 'cors']);
    });

    // Mailchimp sync write-backs (called by the TanStack server)
    $routes->group('mailchimp', ['filter' => ['throttle', 'apiAuth', 'audit']], function ($routes) {
        $routes->post('events', 'MailchimpController::events');
    });

    // Companies
    $routes->group('companies', ['filter' => ['cors', 'throttle', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('/',                    'CompaniesController::index');
        $routes->get('(:num)',               'CompaniesController::show/$1');
        $routes->get('(:num)/contacts',      'CompaniesController::contacts/$1');
        $routes->get('(:num)/descendants',   'CompaniesController::descendants/$1');
        $routes->post('/',                   'CompaniesController::create');
        $routes->put('(:num)',               'CompaniesController::update/$1');
        $routes->delete('(:num)',            'CompaniesController::delete/$1');
        $routes->options('(:any)',           'CompaniesController::options', ['filter' => 'cors']);
    });

    // Attendance
    $routes->group('attendance', ['filter' => ['cors', 'throttle', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('/',          'AttendanceController::index');
        $routes->get('(:num)',     'AttendanceController::show/$1');
        $routes->post('/',         'AttendanceController::create');
        $routes->put('(:num)',     'AttendanceController::update/$1');
        $routes->delete('(:num)',  'AttendanceController::delete/$1');
        $routes->options('(:any)', 'AttendanceController::options', ['filter' => 'cors']);
    });

    // Authors
    $routes->group('authors', ['filter' => ['cors', 'throttle', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('/',                'AuthorsController::index');
        $routes->post('wordpress-status','AuthorsController::wordpressStatus');
        $routes->get('(:num)',           'AuthorsController::show/$1');
        $routes->post('/',               'AuthorsController::create');
        $routes->put('(:num)',           'AuthorsController::update/$1');
        $routes->delete('(:num)',        'AuthorsController::delete/$1');
        $routes->options('(:any)',       'AuthorsController::options', ['filter' => 'cors']);
    });

    // Presentations
    $routes->group('presentations', ['filter' => ['cors', 'throttle', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('/',                'PresentationsController::index');
        $routes->get('awards',           'PresentationsController::awards');
        $routes->get('(:num)',           'PresentationsController::show/$1');
        $routes->get('(:num)/authors',   'AuthorsController::byPresentation/$1');
        $routes->post('/',               'PresentationsController::create');
        $routes->put('(:num)',           'PresentationsController::update/$1');
        $routes->get('(:num)/move-options', 'PresentationsController::moveOptions/$1');
        $routes->post('(:num)/move',     'PresentationsController::move/$1');
        $routes->delete('(:num)',        'PresentationsController::delete/$1');
        $routes->options('(:any)',       'PresentationsController::options', ['filter' => 'cors']);
    });


    // Events (Author Portal — admin-managed)
    $routes->group('events', ['filter' => ['cors', 'throttle', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('/',                              'EventsController::index');
        $routes->get('(:num)',                         'EventsController::show/$1');
        $routes->get('(:num)/company-attendance',      'EventAggregatesController::companyAttendance/$1');
        $routes->get('(:num)/location-attendance',     'EventAggregatesController::locationAttendance/$1');
        $routes->post('/',                             'EventsController::create');
        $routes->put('(:num)',                         'EventsController::update/$1');
        $routes->delete('(:num)',                      'EventsController::delete/$1');
        $routes->options('(:any)',                     'EventsController::options', ['filter' => 'cors']);
    });

    // Sessions (Author Portal — admin-managed)
    $routes->group('sessions', ['filter' => ['cors', 'throttle', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('/',          'SessionsController::index');
        $routes->get('(:num)',     'SessionsController::show/$1');
        $routes->post('/',         'SessionsController::create');
        $routes->put('(:num)',     'SessionsController::update/$1');
        $routes->post('(:num)/presentation-order', 'PresentationsController::reorder/$1');
        $routes->delete('(:num)',  'SessionsController::delete/$1');
        $routes->options('(:any)', 'SessionsController::options', ['filter' => 'cors']);
    });

    // Company Guest Lists (guest-list limits per event/company) + managers + guests
    $routes->group('company-guest-lists', ['filter' => ['cors', 'throttle', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('/',                       'CompanyGuestListsController::index');
        $routes->get('guest-counts',            'CompanyGuestListsController::guestCounts');
        $routes->get('(:num)',                  'CompanyGuestListsController::show/$1');
        $routes->post('/',                      'CompanyGuestListsController::create');
        $routes->put('(:num)',                  'CompanyGuestListsController::update/$1');
        $routes->delete('(:num)',               'CompanyGuestListsController::delete/$1');
        $routes->post('(:num)/rotate-token',    'CompanyGuestListsController::rotateToken/$1');
        $routes->post('(:num)/restore',         'CompanyGuestListsController::restore/$1');
        $routes->get('(:num)/notes',           'CompanyGuestListsController::notes/$1');
        $routes->put('(:num)/notes',           'CompanyGuestListsController::saveNotes/$1');

        $routes->get('(:num)/managers',         'CompanyGuestListsManagersController::index/$1');
        $routes->post('(:num)/managers',        'CompanyGuestListsManagersController::add/$1');
        $routes->delete('(:num)/managers/(:num)', 'CompanyGuestListsManagersController::remove/$1/$2');

        $routes->get('(:num)/guests',           'EventGuestsController::index/$1');
        $routes->post('(:num)/guests',          'EventGuestsController::create/$1');

        $routes->options('(:any)',              'CompanyGuestListsController::options', ['filter' => 'cors']);
    });
    // Guest / attendee TestConX.org accounts (admins only)
    $routes->group('wp-accounts', ['filter' => ['cors', 'throttle', 'apiAuth', 'audit']], function ($routes) {
        $routes->post('email-failed',             'WpAccountsController::emailFailed');
        $routes->get('(:num)/settings',           'WpAccountsController::settings/$1');
        $routes->put('(:num)/settings',           'WpAccountsController::saveSettings/$1');
        $routes->get('(:num)/people',             'WpAccountsController::peopleList/$1');
        $routes->post('(:num)/process',           'WpAccountsController::process/$1');
        $routes->post('(:num)/email-result',      'WpAccountsController::emailResult/$1');
        $routes->post('(:num)/resend/(:num)',     'WpAccountsController::resend/$1/$2');
        $routes->get('(:num)/log',                'WpAccountsController::log/$1');
        $routes->options('(:any)',                'WpAccountsController::options', ['filter' => 'cors']);
    });
    // Post-Event Registration Audit (admins / event managers)
    $routes->group('post-event', ['filter' => ['cors', 'throttle', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('(:num)/adjustments-list', 'PostEventAuditController::adjustmentsList/$1');
        $routes->post('(:num)/add-guest',       'PostEventAuditController::addGuest/$1');
        $routes->get('(:num)/attendance',       'PostEventAuditController::attendancePreview/$1');
        $routes->post('(:num)/attendance',      'PostEventAuditController::finalize/$1');
        $routes->options('(:any)',              'PostEventAuditController::options', ['filter' => 'cors']);
    });
    $routes->group('guests', ['filter' => ['cors', 'throttle', 'apiAuth', 'audit']], function ($routes) {
        $routes->put('(:num)',            'EventGuestsController::update/$1');
        $routes->delete('(:num)',         'EventGuestsController::delete/$1');
        $routes->post('(:num)/restore',   'EventGuestsController::restore/$1');
        $routes->post('(:num)/move',      'EventGuestsController::move/$1');
        $routes->post('(:num)/banquet',   'EventGuestsController::banquet/$1');
        $routes->post('(:num)/golf',      'EventGuestsController::golf/$1');
        $routes->post('mark-bounced',      'EventGuestsController::markBounced');
        $routes->get('event/(:num)',       'EventGuestsController::eventIndex/$1');
        $routes->get('(:num)/badge',       'GuestBadgeController::show/$1');
        $routes->options('(:any)', 'EventGuestsController::options', ['filter' => 'cors']);
    });

    $routes->group('guest-crm', ['filter' => ['cors', 'throttle', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('event/(:num)',   'GuestCrmController::eventIndex/$1');
        $routes->post('(:num)/apply',  'GuestCrmController::apply/$1');
        $routes->post('(:num)/skip',   'GuestCrmController::skip/$1');
        $routes->options('(:any)', 'GuestCrmController::options', ['filter' => 'cors']);
    });

    // Exhibitor Portal — expodirectory lives in the `registration` database
    // (bitswork_registration); coordinators get implicit access to their rows.
    $routes->group('expo-directory', ['filter' => ['cors', 'throttle', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('prior-entries',                'ExpoDirectoryController::priorEntries');
        $routes->post('generate-guest-lists',        'ExpoDirectoryController::generateGuestLists');
        $routes->get('event-counts',                 'ExpoDirectoryController::eventCounts');
        $routes->get('company-search',               'ExpoDirectoryController::companySearch');
        $routes->get('history-report',               'ExpoDirectoryController::eventHistoryReport');
        $routes->get('history/(:num)',               'ExpoDirectoryController::history/$1');
        $routes->get('changes-report',               'ExpoDirectoryController::changesReport');


        // Exhibitor artwork file manager (/public_html/EXPOdirectory) — admin
        // and event managers only. Declared before the (:num) routes.
        $routes->get('files/diag',                   'ExpoDirectoryFilesController::diag');
        $routes->get('files',                        'ExpoDirectoryFilesController::index');
        $routes->post('files/upload',                'ExpoDirectoryFilesController::upload');
        $routes->post('files/mkdir',                 'ExpoDirectoryFilesController::mkdir');

        $routes->get('/',                            'ExpoDirectoryController::index');
        $routes->get('(:num)',                       'ExpoDirectoryController::show/$1');
        $routes->post('/',                           'ExpoDirectoryController::create');
        $routes->put('(:num)',                       'ExpoDirectoryController::update/$1');
        $routes->delete('(:num)',                    'ExpoDirectoryController::delete/$1');
        $routes->post('(:num)/restore',              'ExpoDirectoryController::restore/$1');

        $routes->put('(:num)/tags',                  'ExpoDirectoryController::setTags/$1');

        $routes->get('(:num)/guest-list',            'ExpoDirectoryController::guestList/$1');
        $routes->post('(:num)/guest-list',           'ExpoDirectoryController::createGuestList/$1');

        $routes->get('(:num)/coordinators',          'ExpoDirectoryController::coordinators/$1');
        $routes->post('(:num)/coordinators',         'ExpoDirectoryController::addCoordinator/$1');
        $routes->post('(:num)/coordinators/(:num)/primary', 'ExpoDirectoryController::setPrimaryCoordinator/$1/$2');
        $routes->delete('(:num)/coordinators/(:num)', 'ExpoDirectoryController::removeCoordinator/$1/$2');

        $routes->options('(:any)', 'ExpoDirectoryController::options', ['filter' => 'cors']);
    });

    // Messaging — recipient lists for the in-app exhibitor/author mailer.
    // Admins, expo planners and the event's chairs/managers only.
    $routes->group('messaging', ['filter' => ['cors', 'throttle', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('access',                'MessagingController::access');
        $routes->get('recipients/exhibitors', 'MessagingController::exhibitorRecipients');
        $routes->get('recipients/authors',    'MessagingController::authorRecipients');
        $routes->get('guest-list-access',     'MessagingController::guestListAccess');
        $routes->options('(:any)',            'MessagingController::options', ['filter' => 'cors']);
    });

    // Global exhibitor tags (sponsorship levels / advertising packages)
    $routes->group('expo-tags', ['filter' => ['cors', 'throttle', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('/',          'ExpoTagsController::index');
        $routes->post('/',         'ExpoTagsController::create');
        $routes->put('(:num)',     'ExpoTagsController::update/$1');
        $routes->delete('(:num)',  'ExpoTagsController::delete/$1');
        $routes->options('(:any)', 'ExpoTagsController::options', ['filter' => 'cors']);
    });




    // Author Portal — derived access scopes for the acting user
    $routes->group('author-portal', ['filter' => ['cors', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('access/me',  'AuthorPortalAccessController::me');
        $routes->get('presentations/(:num)/assistants', 'PresentationAssistantsController::index/$1');
        $routes->post('presentations/(:num)/assistants', 'PresentationAssistantsController::create/$1');
        $routes->delete('presentations/(:num)/assistants/(:num)', 'PresentationAssistantsController::delete/$1/$2');
        $routes->get('presentations/(:num)/assistants/(:num)/notification', 'PresentationAssistantsController::notification/$1/$2');
        $routes->put('presentations/(:num)/assistants/(:num)/notification', 'PresentationAssistantsController::notification/$1/$2');
        // Notification / inbound-email helpers (service-key only; no acting user)
        $routes->get('presentations/(:num)/recipients', 'PresentationRecipientsController::recipients/$1');
        $routes->get('presentations/(:num)/contacts',   'PresentationRecipientsController::contacts/$1');
        $routes->get('presentations/(:num)/roles/(:num)', 'PresentationRecipientsController::userRoles/$1/$2');
        $routes->post('inbound/resolve',                'PresentationRecipientsController::resolveInbound');
        // Affiliation snapshot on an author row (admin / event manager only)
        $routes->put('authors/(:num)/presenter', 'AuthorPortalAuthorsController::updatePresenter/$1');
        $routes->put('authors/(:num)/company',          'AuthorPortalAuthorsController::updateCompany/$1');
        $routes->options('(:any)', 'AuthorPortalAccessController::options', ['filter' => 'cors']);
    });

    // Markets (hierarchical tags)
    $routes->group('markets', ['filter' => ['cors', 'throttle', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('/',                       'MarketsController::index');
        $routes->get('(:num)',                  'MarketsController::show/$1');
        $routes->get('(:num)/descendants',      'MarketsController::descendants/$1');
        $routes->post('/',                      'MarketsController::create');
        $routes->put('(:num)',                  'MarketsController::update/$1');
        $routes->delete('(:num)',               'MarketsController::delete/$1');
        $routes->options('(:any)',              'MarketsController::options', ['filter' => 'cors']);
    });

    // ---------------------------------------------------------------------
    // "Me" endpoints — modules + wikis the current user can access
    // ---------------------------------------------------------------------
    $routes->group('me', ['filter' => ['cors', 'apiAuth', 'audit']], function ($routes) {
        $routes->post('modules', 'MeController::modules');
        $routes->post('registrations', 'MeController::registrations');
        $routes->post('registration-profile', 'MeController::registrationProfile');
        $routes->post('managed-registration', 'MeController::managedRegistration');
        $routes->post('wikis',   'MeController::wikis');
        $routes->options('(:any)', 'MeController::options', ['filter' => 'cors']);
    });

    // ---------------------------------------------------------------------
    // Wikis (read/write authority enforced inside controllers via
    // user_wiki_permissions, using the X-Acting-User header)
    // ---------------------------------------------------------------------
    $routes->group('wikis', ['filter' => ['cors', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('/',               'WikiPagesController::listAccessibleWikis');
        $routes->get('([a-z0-9-]+)',         'WikiPagesController::showWiki/$1');
        $routes->get('([a-z0-9-]+)/tree',    'WikiPagesController::tree/$1');
        $routes->options('(:any)',      'WikiPagesController::options', ['filter' => 'cors']);
    });

    $routes->group('wiki-pages', ['filter' => ['cors', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('(:num)',                  'WikiPagesController::show/$1');
        $routes->post('/',                      'WikiPagesController::create');
        $routes->put('(:num)',                  'WikiPagesController::update/$1');
        $routes->delete('(:num)',               'WikiPagesController::delete/$1');
        $routes->get('(:num)/revisions',        'WikiPagesController::revisions/$1');
        $routes->get('(:num)/comments',         'WikiCommentsController::listForPage/$1');
        $routes->post('(:num)/comments',        'WikiCommentsController::create/$1');
        $routes->get('(:num)/attachments',      'WikiAttachmentsController::listForPage/$1');
        $routes->options('(:any)',              'WikiPagesController::options', ['filter' => 'cors']);
    });

    $routes->group('wiki-revisions', ['filter' => ['cors', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('(:num)',          'WikiPagesController::showRevision/$1');
        $routes->post('(:num)/restore', 'WikiPagesController::restoreRevision/$1');
        $routes->options('(:any)',      'WikiPagesController::options', ['filter' => 'cors']);
    });

    $routes->group('wiki-comments', ['filter' => ['cors', 'apiAuth', 'audit']], function ($routes) {
        $routes->put('(:num)',     'WikiCommentsController::update/$1');
        $routes->delete('(:num)',  'WikiCommentsController::delete/$1');
        $routes->options('(:any)', 'WikiCommentsController::options', ['filter' => 'cors']);
    });

    $routes->group('wiki-attachments', ['filter' => ['cors', 'apiAuth', 'audit']], function ($routes) {
        $routes->post('/',         'WikiAttachmentsController::create');
        $routes->post('find',      'WikiAttachmentsController::find');
        $routes->options('(:any)', 'WikiAttachmentsController::options', ['filter' => 'cors']);
    });

    // ---------------------------------------------------------------------
    // Public wiki share endpoints — read-only access via a share token.
    // Still HMAC-protected so only the TanStack server can call them; the
    // TanStack server in turn exposes /p/{token} routes to anonymous visitors.
    // ---------------------------------------------------------------------
    $routes->group('public/wiki', ['filter' => ['cors', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('share/([A-Za-z0-9_-]+)',                          'PublicWikiController::getShare/$1');
        $routes->get('share/([A-Za-z0-9_-]+)/page/(:num)',              'PublicWikiController::getSharePage/$1/$2');
        $routes->get('share/([A-Za-z0-9_-]+)/attachment/(:num)',        'PublicWikiController::getShareAttachment/$1/$2');
        $routes->options('(:any)',                                      'PublicWikiController::options', ['filter' => 'cors']);
    });

    // ---------------------------------------------------------------------
    // Public guest registration — token-scoped, no acting user, no JWT.
    // HMAC-protected so only the TanStack server can call them.
    // ---------------------------------------------------------------------
    $routes->group('public/guest-reg', ['filter' => ['cors', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('([A-Za-z-]+)/([A-Za-z0-9_-]+)',  'PublicGuestRegistrationController::getForm/$1/$2');
        $routes->post('([A-Za-z-]+)/([A-Za-z0-9_-]+)', 'PublicGuestRegistrationController::register/$1/$2');
        $routes->options('(:any)',                      'PublicGuestRegistrationController::options', ['filter' => 'cors']);
    });

    // ---------------------------------------------------------------------
    // Paid public registration: HMAC trusted server only, separate from invites.
    // The Office server verifies capabilities and Stripe before calling writes.
    // ---------------------------------------------------------------------
    $routes->group('public/registration', ['filter' => ['cors', 'apiAuth', 'audit']], function ($routes) {
        $routes->get('events', 'PublicPaidRegistrationController::events');
        $routes->get('events/([A-Za-z0-9_-]+)', 'PublicPaidRegistrationController::bySlug/$1');
        $routes->get('(:num)/publication', 'PublicPaidRegistrationController::publication/$1');
        $routes->post('(:num)/publication', 'PublicPaidRegistrationController::savePublication/$1');
        $routes->post('(:num)/presenters', 'PublicPaidRegistrationController::presenters/$1');
        $routes->post('(:num)/lookup', 'PublicPaidRegistrationController::lookup/$1');
        $routes->post('(:num)/validate', 'PublicPaidRegistrationController::validateOrder/$1');
        $routes->post('(:num)/guests', 'PublicPaidRegistrationController::upsert/$1');
        $routes->post('(:num)/adjustment', 'PublicPaidRegistrationController::adjustment/$1');
        $routes->post('(:num)/confirm', 'PublicPaidRegistrationController::confirm/$1');
        $routes->post('(:num)/emergency', 'PublicPaidRegistrationController::emergency/$1');
    });

    // ---------------------------------------------------------------------
    // Admin module — every endpoint enforces the X-Acting-User has the `admin` module.
    // ---------------------------------------------------------------------
    $routes->group('admin', ['filter' => ['cors', 'apiAuth', 'audit']], function ($routes) {
        $routes->post('users/list',                    'AdminUsersController::listUsers');
        $routes->post('users/get',                     'AdminUsersController::getUser');
        $routes->post('users/create',                  'AdminUsersController::createUser');
        $routes->post('users/update',                  'AdminUsersController::updateUser');
        $routes->post('users/set-modules',             'AdminUsersController::setModules');
        $routes->post('users/set-contact',             'AdminUsersController::setContact');
        $routes->post('users/set-wiki-permission',     'AdminUsersController::setWikiPermission');
        $routes->post('users/reset-password',          'AdminUsersController::resetPassword');
        $routes->post('users/remove-2fa',              'AdminUsersController::remove2fa');
        $routes->post('users/invalidate-passkeys',     'AdminUsersController::invalidatePasskeys');
        $routes->post('users/preprovision-from-contact',  'AdminUsersController::preprovisionFromContact');
        $routes->post('users/check-contact-availability', 'AdminUsersController::checkContactAvailability');
        $routes->get('users/wp-lookup',                   'AdminUsersController::wpLookup');
        $routes->post('audit',                         'AdminUsersController::audit_list');

        // Access Check: sign-in/access diagnosis for one person, plus audited fixes.
        $routes->post('access-check',                  'AdminAccessCheckController::check');
        $routes->post('access-check/fix',              'AdminAccessCheckController::fix');

        $routes->group('logos', function ($routes) {
            $routes->get('',                 'LogosController::index');
            $routes->post('',                'LogosController::create');
            $routes->put('(:num)',           'LogosController::update/$1');
            $routes->delete('(:num)',        'LogosController::delete/$1');
            $routes->post('(:num)/default', 'LogosController::setDefault/$1');
            $routes->options('(:any)',      'LogosController::options', ['filter' => 'cors']);
        });

        $routes->post('wikis/list',                    'AdminUsersController::listWikis');
        $routes->post('wikis/create',                  'AdminUsersController::createWiki');
        $routes->post('wikis/update',                  'AdminUsersController::updateWiki');
        $routes->post('wikis/set-closed',              'AdminUsersController::setWikiClosed');
        $routes->post('wiki-attachments/list',         'WikiAttachmentsAdminController::listAttachments');
        $routes->post('wiki-shares/list',              'WikiSharesController::listShares');
        $routes->post('wiki-shares/create',            'WikiSharesController::createShare');
        $routes->post('wiki-shares/update',            'WikiSharesController::updateShare');
        $routes->post('wiki-shares/revoke',            'WikiSharesController::revokeShare');
        $routes->options('(:any)',                     'AdminUsersController::options', ['filter' => 'cors']);

    });
});



/*
 * --------------------------------------------------------------------
 * Additional Routing
 * --------------------------------------------------------------------
 *
 * There will often be times that you need additional routing and you
 * need it to be able to override any defaults in this file. Environment
 * based routes is one such time. require() additional route files here
 * to make that happen.
 *
 * You will have access to the $routes object within that file without
 * needing to reload it.
 */
if (is_file(APPPATH . 'Config/' . ENVIRONMENT . '/Routes.php')) {
    require APPPATH . 'Config/' . ENVIRONMENT . '/Routes.php';
}
