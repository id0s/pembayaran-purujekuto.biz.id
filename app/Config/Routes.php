<?php

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */
$routes->get('/', 'Home::index');
$routes->get('checkout', 'Payment::checkout');
$routes->get('payment/pay', 'Payment::pay');
$routes->get('payment/check-status/(:any)', 'Payment::checkStatus/$1');
$routes->get('payment/mutasi', 'Payment::mutasiList');
$routes->get('payment/health', 'Payment::health');
$routes->post('payment/update-amount', 'Payment::updateAmount');
$routes->post('payment/cpm-pay', 'Payment::processCPM');
$routes->post('payment/save-merchant', 'Payment::saveMerchantAccount');
$routes->post('payment/simulate-success/(:any)', 'Payment::simulateSuccess/$1');
$routes->post('api/notif', 'Payment::receiveNotif');
$routes->post('api/gopay/hook', 'Payment::gopayHook');
$routes->post('api/gopay/ping', 'Payment::gopayPing');
$routes->get('api/gopay/health', 'Payment::gopayHealth');
$routes->post('api/gopay/request-otp', 'Payment::gopayRequestOtp');
$routes->post('api/gopay/verify-otp', 'Payment::gopayVerifyOtp');
$routes->post('api/gopay/refresh', 'Payment::gopayRefresh');
$routes->post('api/gopay/set-token', 'Payment::gopaySetToken');
$routes->get('api/gopay/mutasi', 'Payment::gopayMutasi');
$routes->post('api/shopee/set-token', 'Payment::shopeeSetToken');
