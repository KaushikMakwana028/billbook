<?php
defined('BASEPATH') or exit('No direct script access allowed');

define('OTP_FIXED_MODE', true);

use \Firebase\JWT\JWT;
use \Firebase\JWT\Key;

require_once FCPATH . 'vendor/autoload.php';

class Api extends CI_Controller
{
    private $jwt_secret = 'b7c1f3e9a2d64c58f19a8e73d0bcb52f8edc6b31a9f71e48d9a7e2f3c1a5b8e9';
    private $jwt_expiry = 365 * 24 * 60 * 60; // 1 year
    private $request_data = null;

    /*=======================================================================
    | CONSTRUCTOR
    |=======================================================================*/

    public function __construct()
    {
        parent::__construct();
        date_default_timezone_set('Asia/Kolkata');

        $this->load->model(['General_model', 'Sales_model', 'Subscription_model']);
        $this->db->query("SET time_zone = '+05:30'");
        $this->load->library(['form_validation']);
        $this->load->helper(['url', 'form']);

        $this->db->query("CREATE TABLE IF NOT EXISTS user_login_otps (
            id INT AUTO_INCREMENT PRIMARY KEY,
            mobile VARCHAR(20) NOT NULL,
            otp VARCHAR(10) NOT NULL,
            expires_at DATETIME NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );");

        $this->db->query("CREATE TABLE IF NOT EXISTS user_registration_otps (
            id INT AUTO_INCREMENT PRIMARY KEY,
            mobile VARCHAR(20) NOT NULL,
            otp VARCHAR(10) NOT NULL,
            expires_at DATETIME NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );");

        $this->db->query("CREATE TABLE IF NOT EXISTS invoice_templates (
            id INT AUTO_INCREMENT PRIMARY KEY,
            admin_id INT NOT NULL,
            name VARCHAR(255) NOT NULL,
            description TEXT,
            primary_color VARCHAR(7) NOT NULL DEFAULT '#4F46E5',
            accent_color VARCHAR(7) NOT NULL DEFAULT '#10B981',
            text_color VARCHAR(7) NOT NULL DEFAULT '#1F2937',
            font VARCHAR(100) NOT NULL DEFAULT 'Poppins',
            layout VARCHAR(50) NOT NULL DEFAULT 'minimal',
            logo_position VARCHAR(20) NOT NULL DEFAULT 'left',
            is_custom TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        );");

        // Load configs safely - fail gracefully if they do not exist
        $this->config->load('razorpay', FALSE, TRUE);
        $this->config->load('shiprocket', FALSE, TRUE);

        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Headers: Authorization, Content-Type');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Content-Type: application/json; charset=UTF-8');

        // Handle browser preflight request
        if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
            http_response_code(200);
            exit;
        }
    }

    /*=======================================================================
    | CORE / SHARED HELPERS
    |=======================================================================*/


    private function send_response(bool $status, string $message, $data = null, int $http_code = 200): void
    {
        http_response_code($http_code);
        echo json_encode([
            'status'  => $status,
            'code'    => $http_code,
            'message' => $message,
            'data'    => $data,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    private function require_method(string $method): void
    {
        $current = strtoupper($_SERVER['REQUEST_METHOD'] ?? '');
        if ($current === 'OPTIONS') {
            $this->send_response(true, 'OK', null, 200);
        }

        if ($current !== strtoupper($method)) {
            // If POST was expected, allow request if body or parameters carry payload
            if (strtoupper($method) === 'POST') {
                $data = $this->request_data();
                if (!empty($data)) {
                    return;
                }
            }
            $this->send_response(false, 'Method not allowed. Please use ' . strtoupper($method) . '.', null, 405);
        }
    }

    private function request_data(): array
    {
        if ($this->request_data !== null) {
            return $this->request_data;
        }

        $raw = $this->input->raw_input_stream;
        $json = !empty($raw) ? json_decode($raw, true) : null;
        $post = $this->input->post() ?: [];
        $get  = $this->input->get() ?: [];

        $this->request_data = array_merge(
            $get,
            $post,
            is_array($json) ? $json : []
        );

        return $this->request_data;
    }

    /**
     * Read one field: JSON body → POST → GET (priority order).
     */
    private function input_value(string $key, string $default = ''): string
    {
        $data = $this->request_data();
        return array_key_exists($key, $data) ? trim((string) $data[$key]) : $default;
    }


    private function resolve_profile_image(?string $profileSource): string
    {
        if (empty($profileSource)) {
            return base_url('assets/images/Default.jpg');
        }

        if (preg_match('#^https?://#i', $profileSource)) {
            return $profileSource;
        }

        if (strpos($profileSource, 'uploads/') === 0 || strpos($profileSource, 'assets/') === 0) {
            return base_url($profileSource);
        }

        return base_url('uploads/profile/' . ltrim($profileSource, '/'));
    }

    private function resolve_product_image(?string $image): string
    {
        if (empty($image)) {
            return base_url('assets/images/Product_Default.png');
        }

        if (preg_match('#^https?://#i', $image)) {
            return $image;
        }

        if (strpos($image, 'uploads/') === 0 || strpos($image, 'assets/') === 0) {
            return base_url($image);
        }

        return base_url('uploads/product/' . ltrim($image, '/'));
    }

    /*=======================================================================
    | AUTH / TOKEN HELPERS
    |=======================================================================*/

    private function validate_token(bool $with_meta = false): object
    {
        $header = $this->input->get_request_header('Authorization', true);

        if (!$header || !preg_match('/Bearer\s(\S+)/', $header, $matches)) {
            $cookieToken = $_COOKIE['bb_auth_token'] ?? (string) ($this->input->cookie('bb_auth_token') ?: '');
            if (!empty($cookieToken)) {
                $token = $cookieToken;
            } else {
                $this->send_response(false, 'Authorization header missing. Please login first.', null, 401);
            }
        } else {
            $token = $matches[1];
        }

        $this->current_token = $token;

        try {
            $decoded = JWT::decode($token, new Key($this->jwt_secret, 'HS256'));
        } catch (Exception $e) {
            $this->send_response(false, 'Token is invalid or expired. Please login again.', null, 401);
        }

        if (
            $this->db->table_exists('token_blacklist') &&
            $this->db
            ->where('token', $token)
            ->where('expires_at >=', date('Y-m-d H:i:s'))
            ->count_all_results('token_blacklist') > 0
        ) {
            $this->send_response(false, 'Token has been logged out. Please login again.', null, 401);
        }

        if (empty($decoded->data->id)) {
            $this->send_response(false, 'Token data is invalid.', null, 401);
        }

        if ($with_meta) {
            $decoded->token = $token;
            return $decoded;
        }

        return $decoded->data;
    }

    private function require_token_user_id(bool $requireActivePlan = true): int
    {
        $token_data = $this->validate_token();
        $user_id = (int) ($token_data->id ?? 0);

        if ($user_id <= 0) {
            $this->send_response(false, 'Token data is invalid.', null, 401);
        }

        $user = $this->db->get_where('users', [
            'id'       => $user_id,
            'isActive' => 1,
        ])->row();

        if (!$user) {
            $this->send_response(false, 'User account not found or inactive.', null, 401);
        }

        if ($requireActivePlan) {
            $subscription = $this->Subscription_model->get_user_subscription($user_id);
            if (empty($subscription['has_active_plan'])) {
                $this->send_response(false, 'Your plan has expired. Please buy a plan to continue.', [
                    'plan_expired' => true,
                    'subscription' => $subscription,
                ], 403);
            }
        }

        return $user_id;
    }

    private function generate_token($user): string
    {
        $user = (object) $user;

        $payload = [
            'iss'  => base_url(),
            'iat'  => time(),
            'exp'  => time() + $this->jwt_expiry,
            'data' => [
                'id'     => $user->id,
                'name'   => $user->name,
                'email'  => $user->email,
                'mobile' => $user->mobile ?? '',
                'role'   => $user->role,
            ],
        ];

        return JWT::encode($payload, $this->jwt_secret, 'HS256');
    }

    private function send_otp_via_sms(string $mobileNo, string $otp): bool
    {
        if (OTP_FIXED_MODE) {
            log_message('info', '[DEV] OTP for ' . $mobileNo . ' is: ' . $otp);
            return true;
        }

        $message = "Hi $mobileNo\n\nYour Verification OTP is $otp Do not share this OTP with anyone for security reasons.\n\nRegards\nOMKARENT";

        $params = [
            'user'     => 'Fitcketsp',
            'key'      => '81a6b2f99cXX',
            'mobile'   => '91' . $mobileNo,
            'message'  => $message,
            'senderid' => 'OENTER',
            'accusage' => '1',
            'entityid' => '1401487200000053882',
            'tempid'   => '1407168611506367587',
        ];

        $url = 'http://mobicomm.dove-sms.com/submitsms.jsp?' . http_build_query($params);

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $response = curl_exec($ch);

        if (curl_errno($ch)) {
            log_message('error', 'OTP SMS cURL Error: ' . curl_error($ch));
            curl_close($ch);
            return false;
        }

        curl_close($ch);
        log_message('info', "OTP sent to $mobileNo. Response: $response");

        return true;
    }

    /*=======================================================================
    | PUBLIC AUTH ENDPOINTS
    |=======================================================================*/

    /*-----------------------------------------------------------------------
    | REGISTER (Sends registration OTP)
    | POST /api/register
    | Body: { "email", "mobile" }
    |-----------------------------------------------------------------------*/
    public function register(): void
    {
        $this->require_method('POST');

        $email         = $this->input_value('email');
        $mobile        = $this->input_value('mobile');

        // Validate basic fields
        if (empty($email) || empty($mobile)) {
            $this->send_response(false, 'Email and mobile are required.', null, 400);
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->send_response(false, 'Please enter a valid email address.', null, 400);
        }

        if (!is_numeric($mobile) || strlen($mobile) !== 10) {
            $this->send_response(false, 'Mobile number must be exactly 10 digits.', null, 400);
        }

        // Check duplicate email / mobile
        if ($this->db->get_where('users', ['email' => $email])->row()) {
            $this->send_response(false, 'This email address is already registered.', null, 400);
        }

        if ($this->db->get_where('users', ['mobile' => $mobile])->row()) {
            $this->send_response(false, 'This mobile number is already registered.', null, 400);
        }

        // Generate default OTP
        $otp = '123456';

        // Clear old registration OTPs for this mobile
        $this->db->where('mobile', $mobile)->delete('user_registration_otps');

        // Store OTP (WITHOUT user_data)
        $this->db->insert('user_registration_otps', [
            'mobile'     => $mobile,
            'otp'        => $otp,
            'expires_at' => date('Y-m-d H:i:s', strtotime('+5 minutes')),
        ]);

        // Send SMS
        $this->send_otp_via_sms($mobile, $otp);

        $this->send_response(true, 'OTP sent successfully to your mobile number.', [
            'masked_mobile' => '*******' . substr($mobile, -4),
            'expires_in'    => '5 minutes',
            'otp'           => $otp
        ]);
    }

    /*-----------------------------------------------------------------------
    | VERIFY REGISTRATION OTP
    | POST /api/register_verify_otp
    | Body: { "mobile", "otp", "full_name", "business_name", "email" } or { "mobile", "otp", "name", "shop_name", "email" }
    |-----------------------------------------------------------------------*/
    public function register_verify_otp(): void
    {
        $this->require_method('POST');

        $mobile        = $this->input_value('mobile');
        $entered_otp   = $this->input_value('otp');
        $name          = $this->input_value('full_name', $this->input_value('name'));
        $business_name = $this->input_value('business_name', $this->input_value('shop_name'));
        $email         = $this->input_value('email');

        // Validate OTP and mobile input
        if (empty($mobile) || empty($entered_otp)) {
            $this->send_response(false, 'Both mobile number and OTP are required.', null, 400);
        }

        // Validate user details are present for insertion
        if (empty($name) || empty($business_name) || empty($email)) {
            $this->send_response(false, 'full_name, business_name, and email are required to complete registration.', null, 400);
        }

        // Sanitise mobile
        $mobile = preg_replace('/[^0-9]/', '', $mobile);
        $mobile = substr($mobile, -10);

        // Find OTP
        $otp_row = $this->db
            ->where('mobile', $mobile)
            ->where('otp', $entered_otp)
            ->where('expires_at >=', date('Y-m-d H:i:s'))
            ->order_by('id', 'DESC')
            ->get('user_registration_otps')
            ->row();

        if (!$otp_row) {
            $this->send_response(false, 'OTP is incorrect or has expired. Please request a new OTP.', null, 400);
        }

        // Check duplicate email / mobile before inserting to users
        $exists = $this->db
            ->group_start()
            ->where('mobile', $mobile)
            ->or_where('email', $email)
            ->group_end()
            ->get('users')
            ->row();

        if ($exists) {
            if ($exists->mobile === $mobile) {
                $this->send_response(false, 'Mobile number already registered.', null, 400);
            } else {
                $this->send_response(false, 'Email address already registered.', null, 400);
            }
        }

        // Create user
        $insertData = [
            'name'            => $name,
            'business_name'   => $business_name,
            'mobile'          => $mobile,
            'email'           => $email,
            'address'         => '',
            'profile_image'   => 'assets/images/Default.jpg',
            'password'        => md5('123456'), // Default password
            'normal_password' => '123456',     // Default normal password
            'role'            => 1,
            'isActive'        => 1,
            'created_on'      => date('Y-m-d')
        ];

        if (!$this->db->insert('users', $insertData)) {
            $this->send_response(false, 'Registration failed. Please try again.', null, 500);
        }

        $new_user_id = $this->db->insert_id();

        // Cleanup used OTP
        $this->db->where('id', $otp_row->id)->delete('user_registration_otps');

        // Get full user object for token
        $user = $this->db->get_where('users', ['id' => $new_user_id])->row();

        // Generate JWT
        $token = $this->generate_token($user);
        $subscription = $this->Subscription_model->get_user_subscription((int) $new_user_id);

        $this->send_response(true, 'Registration successful. You are now logged in.', [
            'token' => $token,
            'user'  => [
                'id'            => (int) $new_user_id,
                'name'          => $user->name,
                'email'         => $user->email,
                'mobile'        => $user->mobile,
                'business_name' => $user->business_name,
                'shop_name'     => $user->business_name, // alias
                'profile_image' => $this->resolve_profile_image($user->profile_image ?? ''),
                'image'         => $this->resolve_profile_image($user->profile_image ?? ''), // alias
                'role'          => (int) $user->role,
                'created_on'    => $user->created_on,
                'subscription'  => $subscription,
            ],
            'subscription' => $subscription,
        ], 201);
    }

    /*-----------------------------------------------------------------------
    | SEND OTP (Login)
    | POST /api/send_otp
    | Body: { "mobile" }
    |-----------------------------------------------------------------------*/
    public function send_otp(): void
    {
        $this->require_method('POST');

        $mobile = $this->input_value('mobile');

        // Validate
        if (empty($mobile)) {
            $this->send_response(false, 'Mobile number is required.', null, 400);
        }

        if (!is_numeric($mobile) || strlen($mobile) !== 10) {
            $this->send_response(false, 'Please enter a valid 10-digit mobile number.', null, 400);
        }

        // Check user exists
        $user = $this->db->get_where('users', ['mobile' => $mobile])->row();

        if (!$user) {
            $this->send_response(false, 'This mobile number is not registered. Please register first.', null, 404);
        }

        if ((int) $user->isActive !== 1) {
            $this->send_response(false, 'Your account is inactive. Please contact support.', null, 403);
        }

        // Generate default OTP
        $otp = '123456';

        // Clear old OTPs for this mobile
        $this->db->where('mobile', $mobile)->delete('user_login_otps');

        // Insert new OTP against mobile (not user_id)
        $this->db->insert('user_login_otps', [
            'mobile'     => $mobile,
            'otp'        => $otp,
            'expires_at' => date('Y-m-d H:i:s', strtotime('+5 minutes')),
        ]);

        // Send SMS
        $this->send_otp_via_sms($mobile, $otp);

        $this->send_response(true, 'OTP sent successfully to your mobile number.', [
            'masked_mobile' => '*******' . substr($mobile, -4),
            'expires_in'    => '5 minutes',
            'otp'           => $otp
        ]);
    }

    /*-----------------------------------------------------------------------
    | RESEND OTP (Login & Register)
    | POST /api/resend_otp
    | Body: { "mobile", "type" } // type is 'login' or 'register'
    |-----------------------------------------------------------------------*/
    public function resend_otp(): void
    {
        $this->require_method('POST');

        $mobile = $this->input_value('mobile');
        $type   = $this->input_value('type', 'login'); // 'login' or 'register'

        // Validate
        if (empty($mobile)) {
            $this->send_response(false, 'Mobile number is required.', null, 400);
        }

        if (!is_numeric($mobile) || strlen($mobile) !== 10) {
            $this->send_response(false, 'Please enter a valid 10-digit mobile number.', null, 400);
        }

        if ($type === 'register') {
            // Check duplicate email / mobile
            if ($this->db->get_where('users', ['mobile' => $mobile])->row()) {
                $this->send_response(false, 'This mobile number is already registered.', null, 400);
            }

            // Generate default OTP
            $otp = '123456';

            // Clear old registration OTPs for this mobile
            $this->db->where('mobile', $mobile)->delete('user_registration_otps');

            // Store OTP
            $this->db->insert('user_registration_otps', [
                'mobile'     => $mobile,
                'otp'        => $otp,
                'expires_at' => date('Y-m-d H:i:s', strtotime('+5 minutes')),
            ]);

            // Send SMS
            $this->send_otp_via_sms($mobile, $otp);

            $this->send_response(true, 'OTP resent successfully to your mobile number.', [
                'masked_mobile' => '*******' . substr($mobile, -4),
                'expires_in'    => '5 minutes',
                'otp'           => $otp
            ]);
        } else {
            // Login type
            // Check user exists
            $user = $this->db->get_where('users', ['mobile' => $mobile])->row();

            if (!$user) {
                $this->send_response(false, 'This mobile number is not registered. Please register first.', null, 404);
            }

            if ((int) $user->isActive !== 1) {
                $this->send_response(false, 'Your account is inactive. Please contact support.', null, 403);
            }

            // Generate default OTP
            $otp = '123456';

            // Clear old OTPs for this mobile
            $this->db->where('mobile', $mobile)->delete('user_login_otps');

            // Insert new OTP against mobile
            $this->db->insert('user_login_otps', [
                'mobile'     => $mobile,
                'otp'        => $otp,
                'expires_at' => date('Y-m-d H:i:s', strtotime('+5 minutes')),
            ]);

            // Send SMS
            $this->send_otp_via_sms($mobile, $otp);

            $this->send_response(true, 'OTP resent successfully to your mobile number.', [
                'masked_mobile' => '*******' . substr($mobile, -4),
                'expires_in'    => '5 minutes',
                'otp'           => $otp
            ]);
        }
    }

    /*-----------------------------------------------------------------------
    | VERIFY OTP (Login)
    | POST /api/verify_otp
    | Body: { "mobile", "otp" }
    |-----------------------------------------------------------------------*/
    public function verify_otp(): void
    {
        $this->require_method('POST');

        $mobile      = $this->input_value('mobile');
        $entered_otp = $this->input_value('otp');

        // Validate
        if (empty($mobile) || empty($entered_otp)) {
            $this->send_response(false, 'Both mobile number and OTP are required.', null, 400);
        }

        // Sanitise mobile
        $mobile = preg_replace('/[^0-9]/', '', $mobile);
        $mobile = substr($mobile, -10);

        // Look up OTP by mobile
        $otp_row = $this->db
            ->where('mobile', $mobile)
            ->where('otp', $entered_otp)
            ->where('expires_at >=', date('Y-m-d H:i:s'))
            ->order_by('id', 'DESC')
            ->get('user_login_otps')
            ->row();

        if (!$otp_row) {
            $this->send_response(false, 'OTP is incorrect or has expired. Please request a new OTP.', null, 400);
        }

        // Find user by mobile
        $user = $this->db->get_where('users', [
            'mobile'   => $mobile,
            'isActive' => 1,
        ])->row();

        if (!$user) {
            $this->send_response(false, 'User not found or account is inactive.', null, 404);
        }

        // Generate JWT
        $token = $this->generate_token($user);

        // Set persistent cookie for mobile native OkHttpClient cookie store (1 year)
        setcookie('bb_auth_token', $token, [
            'expires'  => time() + (86400 * 365),
            'path'     => '/',
            'httponly' => false,
            'samesite' => 'Lax'
        ]);

        // Cleanup used OTP row
        $this->db->where('id', $otp_row->id)->delete('user_login_otps');
        $subscription = $this->Subscription_model->get_user_subscription((int) $user->id);

        $this->send_response(true, 'OTP verified. Login successful.', [
            'token' => $token,
            'user'  => [
                'id'            => (int) $user->id,
                'name'          => $user->name,
                'email'         => $user->email,
                'mobile'        => $user->mobile,
                'business_name' => $user->business_name,
                'shop_name'     => $user->business_name, // alias
                'profile_image' => $this->resolve_profile_image($user->profile_image ?? ''),
                'image'         => $this->resolve_profile_image($user->profile_image ?? ''), // alias
                'role'          => (int) $user->role,
                'created_on'    => $user->created_on,
                'subscription'  => $subscription,
            ],
            'subscription' => $subscription,
        ]);
    }

    /*-----------------------------------------------------------------------
    | LOGOUT USER
    | POST /api/logout
    |-----------------------------------------------------------------------*/
    public function logout(): void
    {
        $this->require_method('POST');

        $decoded = $this->validate_token(true);
        $token = $decoded->token;
        $expires_at = date('Y-m-d H:i:s', $decoded->exp);

        $blacklistData = [
            'token'      => $token,
            'expires_at' => $expires_at,
            'created_at' => date('Y-m-d H:i:s')
        ];

        // Clear persistent cookie
        setcookie('bb_auth_token', '', [
            'expires'  => time() - 3600,
            'path'     => '/',
        ]);

        if ($this->db->insert('token_blacklist', $blacklistData)) {
            $this->send_response(true, 'Logged out successfully.');
        } else {
            $this->send_response(false, 'Logout failed. Please try again.', null, 500);
        }
    }

    /*=======================================================================
    | PROFILE ENDPOINTS (Get / Update Profile)
    |=======================================================================*/

    /*-----------------------------------------------------------------------
    | GET MY PROFILE
    | GET /api/get_my_profile
    | Headers: Authorization: Bearer <token>
    |-----------------------------------------------------------------------*/
    public function get_my_profile(): void
    {
        $this->require_method('GET');
        $user_id = $this->require_token_user_id(false);

        $user = $this->db->get_where('users', ['id' => $user_id])->row();

        if (!$user) {
            $this->send_response(false, 'User not found.', null, 404);
        }

        // Hide password hash
        unset($user->password);
        unset($user->normal_password);

        // Resolve absolute image URL
        $user->profile_image = $this->resolve_profile_image($user->profile_image ?? '');
        $user->image = $user->profile_image; // alias

        $profileData = (array) $user;
        if (!empty($this->current_token)) {
            $profileData['token'] = $this->current_token;
        }
        $profileData['subscription'] = $this->Subscription_model->get_user_subscription((int) $user_id);

        $this->send_response(true, 'Profile fetched successfully.', $profileData);
    }

    /*-----------------------------------------------------------------------
    | UPDATE MY PROFILE (Partial Update)
    | POST /api/update_my_profile
    | Headers: Authorization: Bearer <token>
    | Body: { "full_name" (opt), "business_name" (opt), "email" (opt), "mobile" (opt), "address" (opt), "instagram" (opt), "facebook" (opt) }
    | Files: profile_image (opt)
    |-----------------------------------------------------------------------*/
    public function update_my_profile(): void
    {
        $this->require_method('POST');
        $user_id = $this->require_token_user_id();

        $request = $this->request_data();
        $updateData = [];

        // Check name
        if (array_key_exists('full_name', $request)) {
            $updateData['name'] = trim((string) $request['full_name']);
        } elseif (array_key_exists('name', $request)) {
            $updateData['name'] = trim((string) $request['name']);
        }

        // Check business name
        if (array_key_exists('business_name', $request)) {
            $updateData['business_name'] = trim((string) $request['business_name']);
        } elseif (array_key_exists('shop_name', $request)) {
            $updateData['business_name'] = trim((string) $request['shop_name']);
        }

        // Check address
        if (array_key_exists('address', $request)) {
            $updateData['address'] = trim((string) $request['address']);
        }

        // Check instagram
        if (array_key_exists('instagram', $request)) {
            $updateData['instagram'] = trim((string) $request['instagram']);
        }

        // Check facebook
        if (array_key_exists('facebook', $request)) {
            $updateData['facebook'] = trim((string) $request['facebook']);
        }

        // Check email (need unique validation if modified)
        if (array_key_exists('email', $request)) {
            $email = trim((string) $request['email']);
            if (empty($email)) {
                $this->send_response(false, 'Email cannot be empty.', null, 400);
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->send_response(false, 'Please enter a valid email address.', null, 400);
            }

            // Check if duplicate
            $duplicate = $this->db
                ->where('email', $email)
                ->where('id !=', $user_id)
                ->get('users')
                ->row();
            if ($duplicate) {
                $this->send_response(false, 'This email address is already registered to another user.', null, 400);
            }
            $updateData['email'] = $email;
        }

        // Check mobile (need unique validation if modified)
        if (array_key_exists('mobile', $request)) {
            $mobile = trim((string) $request['mobile']);
            if (empty($mobile)) {
                $this->send_response(false, 'Mobile cannot be empty.', null, 400);
            }
            if (!is_numeric($mobile) || strlen($mobile) !== 10) {
                $this->send_response(false, 'Mobile number must be exactly 10 digits.', null, 400);
            }

            // Check if duplicate
            $duplicate = $this->db
                ->where('mobile', $mobile)
                ->where('id !=', $user_id)
                ->get('users')
                ->row();
            if ($duplicate) {
                $this->send_response(false, 'This mobile number is already registered to another user.', null, 400);
            }
            $updateData['mobile'] = $mobile;
        }

        // Check if file upload is provided
        $profileImageFile = null;
        if (!empty($_FILES['profile_image']['name'])) {
            $profileImageFile = 'profile_image';
        } elseif (!empty($_FILES['image']['name'])) {
            $profileImageFile = 'image';
        }

        if ($profileImageFile) {
            $uploadPath = FCPATH . 'uploads/profile/';
            if (!is_dir($uploadPath)) {
                mkdir($uploadPath, 0777, true);
            }

            $config = [
                'upload_path'   => $uploadPath,
                'allowed_types' => 'jpg|jpeg|png|webp',
                'max_size'      => 2048,
                'encrypt_name'  => true
            ];

            $this->load->library('upload');
            $this->upload->initialize($config);

            if (!$this->upload->do_upload($profileImageFile)) {
                $this->send_response(false, strip_tags($this->upload->display_errors('', '')), null, 400);
            }

            $uploadData = $this->upload->data();
            $updateData['profile_image'] = 'uploads/profile/' . $uploadData['file_name'];
        }

        if (empty($updateData)) {
            $this->send_response(false, 'No fields provided for update.', null, 400);
        }

        // Perform db update
        $this->db->where('id', $user_id)->update('users', $updateData);

        // Fetch updated user record
        $user = $this->db->get_where('users', ['id' => $user_id])->row();

        // Hide password fields
        unset($user->password);
        unset($user->normal_password);

        // Resolve absolute image URL
        $user->profile_image = $this->resolve_profile_image($user->profile_image ?? '');
        $user->image = $user->profile_image; // alias

        $this->send_response(true, 'Profile updated successfully.', $user);
    }

    /*=======================================================================
    | CATEGORY & PRODUCT ENDPOINTS
    |=======================================================================*/

    /*-----------------------------------------------------------------------
    | GET CATEGORY LIST
    | GET /api/get_category_list
    | Headers: Authorization: Bearer <token>
    |-----------------------------------------------------------------------*/
    private function apply_category_filters($db, int $adminId, string $search = '', string $statusFilter = 'active'): void
    {
        $db->where('category.admin_id', $adminId);

        $status = strtolower(trim($statusFilter));
        if ($status === 'inactive' || $status === 'disabled') {
            $db->where('category.isActive', 0);
        } elseif ($status !== 'all') {
            $db->where('category.isActive', 1);
        }

        if ($search !== '') {
            $db->like('category.name', $search);
        }
    }

    public function get_category_list(): void
    {
        $this->require_method('GET');
        $adminId = $this->require_token_user_id();

        $page = (int) $this->input_value('page', '0');
        $limit = max(1, min(100, (int) $this->input_value('limit', '10')));
        $search = trim((string) $this->input_value('search'));
        $statusFilter = trim((string) $this->input_value('status', $this->input_value('status_filter', 'active')));

        if ($page > 0) {
            $this->db->reset_query();
            $this->db->from('category');
            $this->apply_category_filters($this->db, $adminId, $search, $statusFilter);
            $totalRows = (int) $this->db->count_all_results();

            $offset = ($page - 1) * $limit;
            $this->db->reset_query();
            $this->db
                ->select('category.*, COUNT(product.id) AS productCount')
                ->from('category')
                ->join('product', 'product.category_id = category.id', 'left');
            $this->apply_category_filters($this->db, $adminId, $search, $statusFilter);
            $categories = $this->db
                ->group_by('category.id')
                ->order_by('category.id', 'DESC')
                ->limit($limit, $offset)
                ->get()
                ->result_array();

            foreach ($categories as &$cat) {
                $cat['id'] = (int) $cat['id'];
                $cat['productCount'] = (int) ($cat['productCount'] ?? 0);
                $cat['status'] = ((int) ($cat['isActive'] ?? 1)) === 0 ? 'inactive' : 'active';
            }
            unset($cat);

            $totalProductsCount = (int) $this->db
                ->where('admin_id', $adminId)
                ->where('isActive', 1)
                ->count_all_results('product');

            $this->send_response(true, 'Categories fetched successfully.', [
                'categories'           => $categories,
                'total_rows'           => $totalRows,
                'total_pages'          => (int) ceil($totalRows / $limit),
                'current_page'         => $page,
                'limit'                => $limit,
                'total_products_count' => $totalProductsCount,
            ]);
        } else {
            $this->db->reset_query();
            $this->db
                ->select('category.*, COUNT(product.id) AS productCount')
                ->from('category')
                ->join('product', 'product.category_id = category.id', 'left');
            $this->apply_category_filters($this->db, $adminId, $search, $statusFilter);

            $categories = $this->db
                ->group_by('category.id')
                ->order_by('category.id', 'DESC')
                ->get()
                ->result_array();

            foreach ($categories as &$cat) {
                $cat['id'] = (int) $cat['id'];
                $cat['productCount'] = (int) ($cat['productCount'] ?? 0);
                $cat['status'] = ((int) ($cat['isActive'] ?? 1)) === 0 ? 'inactive' : 'active';
            }
            unset($cat);

            $this->send_response(true, 'Categories fetched successfully.', $categories);
        }
    }

    /*-----------------------------------------------------------------------
    | GET CATEGORY DETAIL
    | GET /api/get_category_detail
    | Headers: Authorization: Bearer <token>
    | Query params: category_id
    |-----------------------------------------------------------------------*/
    public function get_category_detail(): void
    {
        $this->require_method('GET');
        $adminId = $this->require_token_user_id();

        $categoryId = (int) $this->input_value('category_id');

        if ($categoryId <= 0) {
            $this->send_response(false, 'category_id is required.', null, 400);
        }

        $category = $this->db
            ->where('id', $categoryId)
            ->where('admin_id', $adminId)
            ->where('isActive', 1)
            ->get('category')
            ->row_array();

        if (empty($category)) {
            $this->send_response(false, 'Category not found.', null, 404);
        }

        $this->send_response(true, 'Category details fetched successfully.', $category);
    }

    /*-----------------------------------------------------------------------
    | GET PRODUCTS BY CATEGORY
    | GET /api/get_products_by_category
    | Headers: Authorization: Bearer <token>
    | Query params: category_id
    |-----------------------------------------------------------------------*/
    public function get_products_by_category(): void
    {
        $this->require_method('GET');
        $adminId = $this->require_token_user_id();

        $categoryId = (int) $this->input_value('category_id');

        if ($categoryId <= 0) {
            $this->send_response(false, 'category_id is required.', null, 400);
        }

        // Verify category exists and belongs to the admin
        $categoryExists = $this->db
            ->where('id', $categoryId)
            ->where('admin_id', $adminId)
            ->where('isActive', 1)
            ->count_all_results('category') > 0;

        if (!$categoryExists) {
            $this->send_response(false, 'Category not found.', null, 404);
        }

        $products = $this->db
            ->select('product.*, category.name AS category_name')
            ->from('product')
            ->join('category', 'category.id = product.category_id', 'left')
            ->where('product.category_id', $categoryId)
            ->where('product.admin_id', $adminId)
            ->where('product.isActive', 1)
            ->order_by('product.id', 'DESC')
            ->get()
            ->result_array();

        // Resolve absolute image URLs
        foreach ($products as &$product) {
            $product['image'] = $this->resolve_product_image($product['image'] ?? '');
        }

        $this->send_response(true, 'Products fetched successfully.', $products);
    }

    /*-----------------------------------------------------------------------
    | GET PRODUCT LIST
    | GET /api/get_product_list
    | Headers: Authorization: Bearer <token>
    |-----------------------------------------------------------------------*/
    private function apply_product_filters(
        $db,
        int $adminId,
        string $search = '',
        int $categoryId = 0,
        string $stockFilter = '',
        string $statusFilter = ''
    ): void {
        $db->where('product.admin_id', $adminId);

        $status = strtolower(trim($statusFilter));
        if ($status === 'active') {
            $db->where('product.isActive', 1)
                ->group_start()
                ->where('category.isActive', 1)
                ->or_where('category.id IS NULL', null, false)
                ->group_end();
        } elseif ($status === 'disabled' || $status === 'inactive') {
            $db->group_start()
                ->where('product.isActive', 0)
                ->or_where('category.isActive', 0)
                ->group_end();
        }

        if ($search !== '') {
            $db->group_start()
                ->like('product.name', $search)
                ->or_like('product.barcode', $search)
                ->or_like('category.name', $search);
            if (preg_match('/^BB0*(\d+)$/i', $search, $bbMatch)) {
                $db->or_where('product.id', (int) $bbMatch[1]);
            }
            $db->group_end();
        }

        if ($categoryId > 0) {
            $db->where('product.category_id', $categoryId);
        }

        $sf = strtolower(trim($stockFilter));
        if ($sf === 'in' || $sf === 'in_stock') {
            $db->where('product.quantity >', 5);
        } elseif ($sf === 'low' || $sf === 'low_stock') {
            $db->where('product.quantity >', 0)->where('product.quantity <=', 5);
        } elseif ($sf === 'out' || $sf === 'out_of_stock') {
            $db->where('product.quantity <=', 0);
        } elseif ($sf === 'low_or_out') {
            $db->where('product.quantity <=', 5);
        }
    }

    private function format_product_row(array $product): array
    {
        $product['image'] = $this->resolve_product_image($product['image'] ?? '');
        $catActive = !array_key_exists('category_is_active', $product) || $product['category_is_active'] === null
            ? 1
            : (int) $product['category_is_active'];
        $prodActive = (int) ($product['isActive'] ?? 1);
        $product['category_is_active'] = $catActive;
        $product['status'] = ($prodActive === 1 && $catActive === 1) ? 'active' : 'inactive';
        return $product;
    }

    public function get_product_list(): void
    {
        $this->require_method('GET');
        $adminId = $this->require_token_user_id();

        $page = (int) $this->input_value('page', '0');
        $limit = max(1, min(100, (int) $this->input_value('limit', '10')));
        $search = trim((string) $this->input_value('search'));
        $categoryId = (int) $this->input_value('category_id');
        $stockFilter = trim((string) $this->input_value('stock_filter'));
        $statusFilter = trim((string) $this->input_value('status_filter', $this->input_value('status')));

        if ($page > 0) {
            $this->db->reset_query();
            $this->db->from('product')
                ->join('category', 'category.id = product.category_id', 'left');
            $this->apply_product_filters($this->db, $adminId, $search, $categoryId, $stockFilter, $statusFilter);
            $totalRows = (int) $this->db->count_all_results();

            $offset = ($page - 1) * $limit;
            $this->db->reset_query();
            $this->db
                ->select('product.*, category.name AS category_name, category.isActive AS category_is_active')
                ->from('product')
                ->join('category', 'category.id = product.category_id', 'left');
            $this->apply_product_filters($this->db, $adminId, $search, $categoryId, $stockFilter, $statusFilter);
            $products = $this->db
                ->order_by('product.id', 'DESC')
                ->limit($limit, $offset)
                ->get()
                ->result_array();

            foreach ($products as &$product) {
                $product = $this->format_product_row($product);
            }
            unset($product);

            // Stats for summary cards
            $allProducts = $this->db
                ->select('product.quantity, product.price, product.purchase_price, product.isActive, category.isActive AS category_is_active')
                ->from('product')
                ->join('category', 'category.id = product.category_id', 'left')
                ->where('product.admin_id', $adminId)
                ->get()
                ->result_array();

            $totalCatalog = count($allProducts);
            $totalValuation = 0;
            $lowStockCount = 0;
            $activeCount = 0;
            $disabledCount = 0;
            foreach ($allProducts as $p) {
                $q = (int) $p['quantity'];
                $cost = (float) ($p['purchase_price'] > 0 ? $p['purchase_price'] : $p['price']);
                $totalValuation += ($q * $cost);
                if ($q <= 5) $lowStockCount++;
                $catAct = $p['category_is_active'] === null ? 1 : (int) $p['category_is_active'];
                if ((int) $p['isActive'] === 1 && $catAct === 1) $activeCount++;
                else $disabledCount++;
            }

            $this->send_response(true, 'Products fetched successfully.', [
                'products'        => $products,
                'total_rows'      => $totalRows,
                'total_pages'     => (int) ceil($totalRows / $limit),
                'current_page'    => $page,
                'limit'           => $limit,
                'total_catalog'   => $totalCatalog,
                'total_valuation' => $totalValuation,
                'low_stock_count' => $lowStockCount,
                'active_count'    => $activeCount,
                'disabled_count'  => $disabledCount,
            ]);
        } else {
            $this->db->reset_query();
            $pQuery = $this->db
                ->select('product.*, category.name AS category_name, category.isActive AS category_is_active')
                ->from('product')
                ->join('category', 'category.id = product.category_id', 'left');
            $this->apply_product_filters($pQuery, $adminId, $search, $categoryId, $stockFilter, $statusFilter);

            $products = $pQuery->order_by('product.id', 'DESC')->get()->result_array();

            // Resolve absolute image URLs & effective status
            foreach ($products as &$product) {
                $product = $this->format_product_row($product);
            }
            unset($product);

            $this->send_response(true, 'Products fetched successfully.', $products);
        }
    }

    /*-----------------------------------------------------------------------
    | GET PRODUCT DETAIL
    | GET /api/get_product_detail
    | Headers: Authorization: Bearer <token>
    | Query params: product_id
    |-----------------------------------------------------------------------*/
    public function get_product_detail(): void
    {
        $this->require_method('GET');
        $adminId = $this->require_token_user_id();

        $productId = (int) $this->input_value('product_id');

        if ($productId <= 0) {
            $this->send_response(false, 'product_id is required.', null, 400);
        }

        $product = $this->db
            ->select('product.*, category.name AS category_name, category.isActive AS category_is_active')
            ->from('product')
            ->join('category', 'category.id = product.category_id', 'left')
            ->where('product.id', $productId)
            ->where('product.admin_id', $adminId)
            ->get()
            ->row_array();

        if (empty($product)) {
            $this->send_response(false, 'Product not found.', null, 404);
        }

        $product = $this->format_product_row($product);

        $this->send_response(true, 'Product details fetched successfully.', $product);
    }

    public function add_category(): void
    {
        $this->require_method('POST');
        $adminId = $this->require_token_user_id();

        $name = trim($this->input_value('name'));
        $status = trim($this->input_value('status', 'active'));

        if (empty($name)) {
            $this->send_response(false, 'Category name is required.', null, 400);
        }

        $insertData = [
            'admin_id'    => $adminId,
            'name'        => $name,
            'isActive'    => $status === 'inactive' ? 0 : 1,
            'created_on'  => date('Y-m-d')
        ];

        $this->db->insert('category', $insertData);
        $categoryId = $this->db->insert_id();

        $newCategory = $this->db->get_where('category', ['id' => $categoryId])->row_array();
        $newCategory['description'] = '';
        $newCategory['icon'] = 'bi-tag';
        $newCategory['color'] = '#4F46E5';
        $newCategory['productCount'] = 0;
        $newCategory['status'] = $newCategory['isActive'] == 0 ? 'inactive' : 'active';

        $this->send_response(true, 'Category added successfully.', $newCategory);
    }

    public function update_category(): void
    {
        $this->require_method('POST');
        $adminId = $this->require_token_user_id();

        $id = (int) $this->input_value('id');
        $name = trim($this->input_value('name'));
        $status = trim($this->input_value('status'));

        if ($id <= 0) {
            $this->send_response(false, 'Category ID is required.', null, 400);
        }

        $category = $this->db->get_where('category', ['id' => $id, 'admin_id' => $adminId])->row_array();
        if (empty($category)) {
            $this->send_response(false, 'Category not found.', null, 404);
        }

        $updateData = [];
        if ($name !== null && $name !== '') $updateData['name'] = $name;
        if ($status !== null && $status !== '') $updateData['isActive'] = $status === 'inactive' ? 0 : 1;

        if (!empty($updateData)) {
            $this->db->where('id', $id)->where('admin_id', $adminId)->update('category', $updateData);
        }

        $updatedCategory = $this->db->get_where('category', ['id' => $id])->row_array();
        $updatedCategory['description'] = '';
        $updatedCategory['icon'] = 'bi-tag';
        $updatedCategory['color'] = '#4F46E5';
        $productCount = $this->db->where('category_id', $id)->where('isActive', 1)->count_all_results('product');
        $updatedCategory['productCount'] = $productCount;
        $updatedCategory['status'] = $updatedCategory['isActive'] == 0 ? 'inactive' : 'active';

        $this->send_response(true, 'Category updated successfully.', $updatedCategory);
    }

    public function delete_category(): void
    {
        $this->require_method('POST');
        $adminId = $this->require_token_user_id();

        $id = (int) $this->input_value('id');
        if ($id <= 0) {
            $id = (int) $this->input_value('category_id');
        }

        if ($id <= 0) {
            $this->send_response(false, 'Category ID is required.', null, 400);
        }

        $category = $this->db->get_where('category', ['id' => $id, 'admin_id' => $adminId])->row_array();
        if (empty($category)) {
            $this->send_response(false, 'Category not found.', null, 404);
        }

        $this->db->where('id', $id)->where('admin_id', $adminId)->update('category', ['isActive' => 0]);

        $this->send_response(true, 'Category deleted successfully.', ['id' => $id]);
    }

    public function add_product(): void
    {
        $this->require_method('POST');
        $adminId = $this->require_token_user_id();

        $name = trim($this->input_value('name'));
        $categoryId = (int) $this->input_value('category');
        if ($categoryId <= 0) {
            $categoryId = (int) $this->input_value('category_id');
        }
        $description = trim($this->input_value('description'));
        $salePrice = (float) $this->input_value('price');
        $purchasePrice = (float) $this->input_value('costPrice');
        $quantity = (int) $this->input_value('stock');
        $isActive = trim($this->input_value('status', 'active')) === 'inactive' ? 0 : 1;
        $barcode = trim((string) $this->input_value('barcode'));
        if ($barcode === '') {
            $barcode = $this->generate_unique_barcode($adminId);
        }

        if (empty($name)) {
            $this->send_response(false, 'Product name is required.', null, 400);
        }
        if ($categoryId <= 0) {
            $this->send_response(false, 'Valid category ID is required.', null, 400);
        }

        $productImageFile = null;
        if (!empty($_FILES['product_image']['name'])) {
            $productImageFile = 'product_image';
        } elseif (!empty($_FILES['image']['name'])) {
            $productImageFile = 'image';
        }

        $imagePath = null;
        if ($productImageFile) {
            $uploadPath = FCPATH . 'uploads/product/';
            if (!is_dir($uploadPath)) {
                mkdir($uploadPath, 0777, true);
            }

            $config = [
                'upload_path'   => $uploadPath,
                'allowed_types' => 'jpg|jpeg|png|webp',
                'max_size'      => 5120,
                'encrypt_name'  => true
            ];

            $this->load->library('upload');
            $this->upload->initialize($config);

            if ($this->upload->do_upload($productImageFile)) {
                $uploadData = $this->upload->data();
                $imagePath = $uploadData['file_name'];
            } else {
                $this->send_response(false, strip_tags($this->upload->display_errors('', '')), null, 400);
            }
        }

        $insertData = [
            'admin_id'       => $adminId,
            'category_id'    => $categoryId,
            'name'           => $name,
            'description'    => $description,
            'purchase_price' => $purchasePrice,
            'sale_price'     => $salePrice,
            'price'          => $salePrice,
            'quantity'       => $quantity,
            'barcode'        => $barcode,
            'image'          => $imagePath,
            'isActive'       => $isActive,
            'created_on'     => date('Y-m-d')
        ];

        $this->db->insert('product', $insertData);
        $productId = $this->db->insert_id();

        $newProduct = $this->db
            ->select('product.*, category.name AS category_name, category.isActive AS category_is_active')
            ->from('product')
            ->join('category', 'category.id = product.category_id', 'left')
            ->where('product.id', $productId)
            ->get()
            ->row_array();

        $newProduct = $this->format_product_row($newProduct);

        $this->send_response(true, 'Product added successfully.', $newProduct);
    }

    public function update_product(): void
    {
        $this->require_method('POST');
        $adminId = $this->require_token_user_id();

        $id = (int) $this->input_value('id');
        if ($id <= 0) {
            $id = (int) $this->input_value('product_id');
        }

        if ($id <= 0) {
            $this->send_response(false, 'Product ID is required.', null, 400);
        }

        $product = $this->db->get_where('product', ['id' => $id, 'admin_id' => $adminId])->row_array();
        if (empty($product)) {
            $this->send_response(false, 'Product not found.', null, 404);
        }

        $name = $this->input_value('name');
        $categoryId = (int) $this->input_value('category');
        if ($categoryId <= 0) {
            $categoryId = (int) $this->input_value('category_id');
        }
        $description = $this->input_value('description');
        $salePriceStr = $this->input_value('price');
        $purchasePriceStr = $this->input_value('costPrice');
        $quantityStr = $this->input_value('stock');
        $status = $this->input_value('status');

        $updateData = [];
        if ($name !== null && trim($name) !== '') $updateData['name'] = trim($name);
        if ($categoryId > 0) $updateData['category_id'] = $categoryId;
        if ($description !== null) $updateData['description'] = trim($description);
        if ($salePriceStr !== null && $salePriceStr !== '') {
            $updateData['sale_price'] = (float)$salePriceStr;
            $updateData['price'] = (float)$salePriceStr;
        }
        if ($purchasePriceStr !== null && $purchasePriceStr !== '') $updateData['purchase_price'] = (float)$purchasePriceStr;
        if ($quantityStr !== null && $quantityStr !== '') $updateData['quantity'] = (int)$quantityStr;
        if ($status !== null && $status !== '') $updateData['isActive'] = trim($status) === 'inactive' ? 0 : 1;

        $barcode = $this->input_value('barcode');
        if ($barcode !== null) {
            $barcode = trim((string) $barcode);
            if ($barcode === '') {
                $barcode = !empty($product['barcode']) ? $product['barcode'] : $this->generate_unique_barcode($adminId);
            }
            $updateData['barcode'] = $barcode;
        }

        $productImageFile = null;
        if (!empty($_FILES['product_image']['name'])) {
            $productImageFile = 'product_image';
        } elseif (!empty($_FILES['image']['name'])) {
            $productImageFile = 'image';
        }

        $removeImage = trim((string) $this->input_value('remove_image'));
        if ($removeImage === '1' || strtolower($removeImage) === 'true') {
            $updateData['image'] = null;
        }

        if ($productImageFile) {
            $uploadPath = FCPATH . 'uploads/product/';
            if (!is_dir($uploadPath)) {
                mkdir($uploadPath, 0777, true);
            }

            $config = [
                'upload_path'   => $uploadPath,
                'allowed_types' => 'jpg|jpeg|png|webp',
                'max_size'      => 5120,
                'encrypt_name'  => true
            ];

            $this->load->library('upload');
            $this->upload->initialize($config);

            if ($this->upload->do_upload($productImageFile)) {
                $uploadData = $this->upload->data();
                $updateData['image'] = $uploadData['file_name'];
            } else {
                $this->send_response(false, strip_tags($this->upload->display_errors('', '')), null, 400);
            }
        }

        if (!empty($updateData)) {
            $this->db->where('id', $id)->where('admin_id', $adminId)->update('product', $updateData);
        }

        $updatedProduct = $this->db
            ->select('product.*, category.name AS category_name, category.isActive AS category_is_active')
            ->from('product')
            ->join('category', 'category.id = product.category_id', 'left')
            ->where('product.id', $id)
            ->get()
            ->row_array();

        $updatedProduct = $this->format_product_row($updatedProduct);

        $this->send_response(true, 'Product updated successfully.', $updatedProduct);
    }

    public function delete_product(): void
    {
        $this->require_method('POST');
        $adminId = $this->require_token_user_id();

        $id = (int) $this->input_value('id');
        if ($id <= 0) {
            $id = (int) $this->input_value('product_id');
        }

        if ($id <= 0) {
            $this->send_response(false, 'Product ID is required.', null, 400);
        }

        $product = $this->db->get_where('product', ['id' => $id, 'admin_id' => $adminId])->row_array();
        if (empty($product)) {
            $this->send_response(false, 'Product not found.', null, 404);
        }

        $this->db->where('id', $id)->where('admin_id', $adminId)->delete('product');

        $this->send_response(true, 'Product deleted successfully.', ['id' => $id]);
    }

    public function generate_barcode(): void
    {
        $this->require_method('GET');
        $adminId = $this->require_token_user_id();
        $code = $this->generate_unique_barcode($adminId);
        $this->send_response(true, 'Unique barcode generated.', ['barcode' => $code]);
    }

    public function get_barcode_sheet(): void
    {
        $this->require_method('GET');
        $adminId = $this->require_token_user_id();
        $idsParam = trim((string) $this->input_value('ids'));

        if (empty($idsParam)) {
            $this->send_response(false, 'No products selected for barcode printing.', null, 400);
        }

        $pairs = explode(',', $idsParam);
        $idCopiesMap = [];
        $productIds = [];

        foreach ($pairs as $pair) {
            $parts = explode(':', $pair);
            $pid = (int) ($parts[0] ?? 0);
            $copies = isset($parts[1]) ? max(1, min(100, (int) $parts[1])) : 1;
            if ($pid > 0) {
                $idCopiesMap[$pid] = $copies;
                $productIds[] = $pid;
            }
        }

        if (empty($productIds)) {
            $this->send_response(false, 'Invalid product IDs.', null, 400);
        }

        $products = $this->db
            ->where('admin_id', $adminId)
            ->where_in('id', $productIds)
            ->get('product')
            ->result_array();

        if (empty($products)) {
            $this->send_response(false, 'No matching products found.', null, 404);
        }

        require_once FCPATH . 'vendor/autoload.php';
        $generator = new \Picqer\Barcode\BarcodeGeneratorPNG();

        $items = [];
        foreach ($products as $prod) {
            $barcodeVal = trim((string) ($prod['barcode'] ?? ''));
            if ($barcodeVal === '') {
                $barcodeVal = $this->generate_unique_barcode($adminId);
                $this->db->where('id', $prod['id'])->update('product', ['barcode' => $barcodeVal]);
            }
            $copies = $idCopiesMap[$prod['id']] ?? 1;

            $pngData = $generator->getBarcode($barcodeVal, $generator::TYPE_CODE_128, 2, 55);
            $base64 = base64_encode($pngData);

            $items[] = [
                'product_id'   => (int) $prod['id'],
                'product_name' => $prod['name'],
                'sale_price'   => (float) ($prod['sale_price'] ?? $prod['price'] ?? 0),
                'barcode'      => $barcodeVal,
                'image_base64' => $base64,
                'copies'       => $copies,
            ];
        }

        $this->send_response(true, 'Barcode sheet data generated.', ['items' => $items]);
    }

    private function generate_unique_barcode(int $adminId): string
    {
        do {
            $code = (string) mt_rand(100000, 999999);
            $exists = $this->db
                ->where('barcode', $code)
                ->where('admin_id', $adminId)
                ->count_all_results('product');
        } while ($exists > 0);

        return $code;
    }

    /*=======================================================================
    | BACKWARD COMPATIBLE WRAPPER METHODS
    |=======================================================================*/

    public function login(): void
    {
        $this->verify_otp();
    }

    /*=======================================================================
    | SALES CRUD ENDPOINTS
    |=======================================================================*/

    /*-----------------------------------------------------------------------
    | CUSTOMER LOOKUP BY PHONE
    | GET /api/customer_lookup
    | Headers: Authorization: Bearer <token>
    | Query params: phone
    |-----------------------------------------------------------------------*/
    public function customer_lookup(): void
    {
        $this->require_method('GET');
        $adminId = $this->require_token_user_id();

        $phone = preg_replace('/\D+/', '', (string) $this->input_value('phone'));

        if ($phone === '') {
            $this->send_response(false, 'Phone number is required.', null, 400);
        }

        $customer = $this->db
            ->where('admin_id', $adminId)
            ->where('phone', $phone)
            ->where('isActive', 1)
            ->get('customers')
            ->row_array();

        if ($customer) {
            $this->send_response(true, 'Customer details fetched successfully.', $customer);
        } else {
            $this->send_response(false, 'Customer not found.', null, 404);
        }
    }

    private function apply_party_filters(
        $db,
        int $adminId,
        string $search = '',
        string $type = '',
        string $statusFilter = ''
    ): void {
        $db->where('customers.admin_id', $adminId)
            ->where('customers.isActive', 1);

        if ($search !== '') {
            $db->group_start()
                ->like('customers.name', $search)
                ->or_like('customers.phone', $search)
                ->or_like('customers.email', $search)
                ->or_like('customers.company', $search)
                ->or_like('customers.gstin', $search)
                ->group_end();
        }

        if ($type !== '' && strtolower($type) !== 'all') {
            $normType = strtolower($type);
            if ($normType === 'customer') {
                $db->group_start()
                    ->where('LOWER(customers.type)', 'customer')
                    ->or_where('customers.type', '')
                    ->or_where('customers.type IS NULL', null, false)
                    ->group_end();
            } else {
                $db->where('LOWER(customers.type)', $normType);
            }
        }

        $status = strtolower(trim($statusFilter));
        if ($status === 'pending' || $status === 'outstanding') {
            $db->where('EXISTS (SELECT 1 FROM sales s_out WHERE s_out.customer_id = customers.id AND s_out.admin_id = ' . (int) $adminId . ' AND LOWER(COALESCE(NULLIF(s_out.status, ""), "paid")) != "paid")', null, false);
        } elseif ($status === 'active') {
            $db->group_start()
                ->where('LOWER(customers.status)', 'active')
                ->or_where('customers.status', '')
                ->or_where('customers.status IS NULL', null, false)
                ->group_end();
        } elseif ($status === 'inactive') {
            $db->where('LOWER(customers.status)', 'inactive');
        }
    }

    /*-----------------------------------------------------------------------
    | GET PARTIES LIST
    | GET /api/get_parties_list
    | Headers: Authorization: Bearer <token>
    | Query params: search, type, status, page, limit
    |-----------------------------------------------------------------------*/
    public function get_parties_list(): void
    {
        $this->require_method('GET');
        $adminId = $this->require_token_user_id();

        $page = (int) $this->input_value('page', '0');
        $limit = max(1, min(100, (int) $this->input_value('limit', '10')));
        $search = trim((string) $this->input_value('search'));
        $type = trim((string) $this->input_value('type'));
        $statusFilter = trim((string) $this->input_value('status', $this->input_value('status_filter')));

        if ($page > 0) {
            $this->db->reset_query();
            $this->db->from('customers');
            $this->apply_party_filters($this->db, $adminId, $search, $type, $statusFilter);
            $totalRows = (int) $this->db->count_all_results();

            $offset = ($page - 1) * $limit;
            $this->db->reset_query();
            $this->db
                ->select('customers.*, 
                    COALESCE(SUM(sales.grand_total), 0) AS total_business,
                    COALESCE(SUM(CASE WHEN LOWER(COALESCE(NULLIF(sales.status, ""), "paid")) != "paid" THEN sales.grand_total ELSE 0 END), 0) AS outstanding_amount,
                    COUNT(sales.id) AS invoice_count,
                    MAX(sales.sale_date) AS last_invoice_date')
                ->from('customers')
                ->join('sales', 'sales.customer_id = customers.id AND sales.admin_id = ' . (int) $adminId, 'left');
            $this->apply_party_filters($this->db, $adminId, $search, $type, $statusFilter);
            $parties = $this->db
                ->group_by('customers.id')
                ->order_by('customers.id', 'DESC')
                ->limit($limit, $offset)
                ->get()
                ->result_array();

            foreach ($parties as &$p) {
                $p['id'] = (int) $p['id'];
                $p['total_business'] = (float) $p['total_business'];
                $p['outstanding_amount'] = (float) $p['outstanding_amount'];
                $p['invoice_count'] = (int) ($p['invoice_count'] ?? 0);
            }
            unset($p);

            // Stats across matching parties / sales for this business
            $statsRow = $this->db
                ->select('COALESCE(SUM(grand_total), 0) AS total_vol, COALESCE(SUM(CASE WHEN LOWER(COALESCE(status, "paid")) != "paid" THEN grand_total ELSE 0 END), 0) AS total_outstanding', false)
                ->from('sales')
                ->where('admin_id', $adminId)
                ->get()
                ->row();

            $totalSalesVol = (float) ($statsRow->total_vol ?? 0);
            $totalOutstanding = (float) ($statsRow->total_outstanding ?? 0);

            $this->send_response(true, 'Parties list fetched successfully.', [
                'parties'            => $parties,
                'total_rows'         => $totalRows,
                'total_pages'        => (int) ceil($totalRows / $limit),
                'current_page'       => $page,
                'limit'              => $limit,
                'total_sales_volume' => $totalSalesVol,
                'total_outstanding'  => $totalOutstanding,
            ]);
        } else {
            $this->db->select('customers.*, 
                COALESCE(SUM(sales.grand_total), 0) AS total_business,
                COALESCE(SUM(CASE WHEN LOWER(COALESCE(sales.status, "paid")) != "paid" THEN sales.grand_total ELSE 0 END), 0) AS outstanding_amount,
                COUNT(sales.id) AS invoice_count,
                MAX(sales.sale_date) AS last_invoice_date')
                ->from('customers')
                ->join('sales', 'sales.customer_id = customers.id AND sales.admin_id = ' . (int) $adminId, 'left');
            $this->apply_party_filters($this->db, $adminId, $search, $type, $statusFilter);

            $parties = $this->db->group_by('customers.id')
                ->order_by('customers.id', 'DESC')
                ->get()
                ->result_array();

            foreach ($parties as &$p) {
                $p['id'] = (int) $p['id'];
                $p['total_business'] = (float) $p['total_business'];
                $p['outstanding_amount'] = (float) $p['outstanding_amount'];
                $p['invoice_count'] = (int) ($p['invoice_count'] ?? 0);
            }
            unset($p);

            $this->send_response(true, 'Parties list fetched successfully.', $parties);
        }
    }

    /*-----------------------------------------------------------------------
    | ADD PARTY
    | POST /api/add_party
    | Headers: Authorization: Bearer <token>
    | Body: { "name", "type", "phone", "email", "company", "gstin", "address", "city", "state", "country", "pincode", "notes", "status" }
    |-----------------------------------------------------------------------*/
    public function add_party(): void
    {
        $this->require_method('POST');
        $adminId = $this->require_token_user_id();
        $request = $this->request_data();

        $name = trim((string)($request['name'] ?? ''));
        if (empty($name)) {
            $this->send_response(false, 'Name is required.', null, 400);
        }

        $phone = trim((string)($request['phone'] ?? ''));
        if (!empty($phone) && !preg_match('/^[0-9]{10,15}$/', $phone)) {
            $this->send_response(false, 'Invalid phone number format.', null, 400);
        }

        $data = [
            'admin_id' => $adminId,
            'type' => trim((string)($request['type'] ?? 'customer')),
            'name' => $name,
            'company' => trim((string)($request['company'] ?? '')),
            'gstin' => trim((string)($request['gstin'] ?? '')),
            'email' => trim((string)($request['email'] ?? '')),
            'phone' => $phone,
            'address' => trim((string)($request['address'] ?? '')),
            'city' => trim((string)($request['city'] ?? '')),
            'state' => trim((string)($request['state'] ?? '')),
            'country' => trim((string)($request['country'] ?? 'India')),
            'pincode' => trim((string)($request['pincode'] ?? '')),
            'notes' => trim((string)($request['notes'] ?? '')),
            'status' => trim((string)($request['status'] ?? 'active')),
            'created_on' => date('Y-m-d'),
            'isActive' => 1
        ];

        $this->db->insert('customers', $data);
        $partyId = $this->db->insert_id();

        if ($partyId) {
            $data['id'] = (int)$partyId;
            $data['total_business'] = 0.0;
            $data['outstanding_amount'] = 0.0;
            $this->send_response(true, 'Party created successfully.', $data, 201);
        } else {
            $this->send_response(false, 'Failed to create party.', null, 500);
        }
    }

    /*-----------------------------------------------------------------------
    | UPDATE PARTY
    | POST /api/update_party
    | Headers: Authorization: Bearer <token>
    | Body: { "id", "name", "type", "phone", "email", "company", "gstin", "address", "city", "state", "country", "pincode", "notes", "status" }
    |-----------------------------------------------------------------------*/
    public function update_party(): void
    {
        $this->require_method('POST');
        $adminId = $this->require_token_user_id();
        $request = $this->request_data();

        $partyId = (int) ($request['id'] ?? 0);
        if ($partyId <= 0) {
            $this->send_response(false, 'Valid ID is required.', null, 400);
        }

        $name = trim((string)($request['name'] ?? ''));
        if (empty($name)) {
            $this->send_response(false, 'Name is required.', null, 400);
        }

        $phone = trim((string)($request['phone'] ?? ''));
        if (!empty($phone) && !preg_match('/^[0-9]{10,15}$/', $phone)) {
            $this->send_response(false, 'Invalid phone number format.', null, 400);
        }

        $existing = $this->db->where('id', $partyId)->where('admin_id', $adminId)->get('customers')->row_array();
        if (empty($existing)) {
            $this->send_response(false, 'Party not found.', null, 404);
        }

        $data = [
            'type' => trim((string)($request['type'] ?? $existing['type'])),
            'name' => $name,
            'company' => trim((string)($request['company'] ?? '')),
            'gstin' => trim((string)($request['gstin'] ?? '')),
            'email' => trim((string)($request['email'] ?? '')),
            'phone' => $phone,
            'address' => trim((string)($request['address'] ?? '')),
            'city' => trim((string)($request['city'] ?? '')),
            'state' => trim((string)($request['state'] ?? '')),
            'country' => trim((string)($request['country'] ?? 'India')),
            'pincode' => trim((string)($request['pincode'] ?? '')),
            'notes' => trim((string)($request['notes'] ?? '')),
            'status' => trim((string)($request['status'] ?? $existing['status'])),
        ];

        $this->db->where('id', $partyId)->where('admin_id', $adminId)->update('customers', $data);

        $updated = $this->db->select('customers.*, 
            COALESCE(SUM(sales.grand_total), 0) AS total_business,
            COALESCE(SUM(CASE WHEN sales.status != "paid" THEN sales.grand_total ELSE 0 END), 0) AS outstanding_amount')
            ->from('customers')
            ->join('sales', 'sales.customer_id = customers.id', 'left')
            ->where('customers.id', $partyId)
            ->where('customers.admin_id', $adminId)
            ->group_by('customers.id')
            ->get()
            ->row_array();

        if ($updated) {
            $updated['id'] = (int)$updated['id'];
            $updated['total_business'] = (float)$updated['total_business'];
            $updated['outstanding_amount'] = (float)$updated['outstanding_amount'];
            $this->send_response(true, 'Party updated successfully.', $updated);
        } else {
            $this->send_response(false, 'Failed to retrieve updated party.', null, 500);
        }
    }

    /*-----------------------------------------------------------------------
    | DELETE PARTY
    | POST /api/delete_party
    | Headers: Authorization: Bearer <token>
    | Body: { "id" }
    |-----------------------------------------------------------------------*/
    public function delete_party(): void
    {
        $this->require_method('POST');
        $adminId = $this->require_token_user_id();
        $request = $this->request_data();

        $partyId = (int) ($request['id'] ?? 0);
        if ($partyId <= 0) {
            $this->send_response(false, 'Valid ID is required.', null, 400);
        }

        $existing = $this->db->where('id', $partyId)->where('admin_id', $adminId)->get('customers')->row_array();
        if (empty($existing)) {
            $this->send_response(false, 'Party not found.', null, 404);
        }

        $this->db->where('id', $partyId)->where('admin_id', $adminId)->update('customers', ['isActive' => 0]);
        $this->send_response(true, 'Party deleted successfully.');
    }

    private function normalize_filter_date(string $rawDate): string
    {
        $rawDate = trim($rawDate);
        if ($rawDate === '') {
            return '';
        }
        $ts = strtotime(str_replace('/', '-', $rawDate));
        return $ts !== false ? date('Y-m-d', $ts) : '';
    }

    /*-----------------------------------------------------------------------
    | GET SALES LIST
    | GET /api/get_sales_list
    | Headers: Authorization: Bearer <token>
    | Query params: search, from_date/date_from, to_date/date_to, status, customer_id, page, limit
    |-----------------------------------------------------------------------*/
    public function get_sales_list(): void
    {
        $this->require_method('GET');
        $adminId = $this->require_token_user_id();

        $rawFrom = $this->input_value('from_date', $this->input_value('date_from'));
        $rawTo   = $this->input_value('to_date', $this->input_value('date_to'));
        $status  = strtolower(trim((string) $this->input_value('status', $this->input_value('status_filter'))));
        $customerId = (int) $this->input_value('customer_id', '0');

        $filters = [
            'search'      => trim((string) $this->input_value('search')),
            'date_from'   => $this->normalize_filter_date($rawFrom),
            'date_to'     => $this->normalize_filter_date($rawTo),
            'status'      => $status,
            'customer_id' => $customerId,
        ];

        $page = max(1, (int) $this->input_value('page', '1'));
        $limit = max(1, min(100, (int) $this->input_value('limit', '10')));
        $offset = ($page - 1) * $limit;

        $totalRows = $this->Sales_model->get_sales_count($adminId, $filters);
        $sales = $this->Sales_model->get_sales($adminId, $filters, $limit, $offset);

        // Fetch totals (grand total revenue and total profit) for search & filter context
        $totalsQuery = $this->db
            ->select('COALESCE(SUM(sales.grand_total), 0) AS total_sales, COALESCE(SUM(si.profit), 0) AS total_profit', false)
            ->from('sales')
            ->join('(SELECT sale_id, SUM(line_total - (COALESCE(purchase_price, 0) * quantity)) AS profit FROM sale_items GROUP BY sale_id) si', 'si.sale_id = sales.id', 'left')
            ->where('sales.admin_id', $adminId);

        if (!empty($filters['search'])) {
            $search = $filters['search'];
            $totalsQuery->join('customers', 'customers.id = sales.customer_id', 'left')
                ->group_start()
                ->like('sales.invoice_number', $search)
                ->or_like('customers.name', $search)
                ->or_like('customers.phone', $search)
                ->group_end();
        }
        if (!empty($filters['date_from'])) {
            $totalsQuery->where('DATE(sales.sale_date) >=', $filters['date_from']);
        }
        if (!empty($filters['date_to'])) {
            $totalsQuery->where('DATE(sales.sale_date) <=', $filters['date_to']);
        }
        if ($status !== '' && $status !== 'all') {
            $totalsQuery->where('LOWER(COALESCE(NULLIF(sales.status, ""), "paid")) =', $status);
        }
        if ($customerId > 0) {
            $totalsQuery->where('sales.customer_id', $customerId);
        }
        $totalsRow = $totalsQuery->get()->row_array();
        $totalRevenue = (float) ($totalsRow['total_sales'] ?? 0);
        $totalProfit  = (float) ($totalsRow['total_profit'] ?? 0);

        foreach ($sales as &$s) {
            $s['print_invoice_url'] = base_url('sales/print_invoice/' . $s['id']);
            $pdfFile = FCPATH . 'uploads/invoices/invoice-' . $s['id'] . '.pdf';
            $jpgFile = FCPATH . 'uploads/invoices/invoice-' . $s['id'] . '.jpg';
            $s['invoice_pdf_url'] = file_exists($pdfFile) ? base_url('uploads/invoices/invoice-' . $s['id'] . '.pdf') : null;
            $s['invoice_image_url'] = file_exists($jpgFile) ? base_url('uploads/invoices/invoice-' . $s['id'] . '.jpg') : null;
            $s['whatsapp_url'] = $this->build_client_whatsapp_url($s);
        }
        unset($s);

        $this->send_response(true, 'Sales list fetched successfully.', [
            'sales'         => $sales,
            'total_rows'    => $totalRows,
            'total_pages'   => ceil($totalRows / $limit),
            'current_page'  => $page,
            'total_revenue' => $totalRevenue,
            'total_sales'   => $totalRevenue,
            'total_profit'  => $totalProfit,
        ]);
    }

    /*-----------------------------------------------------------------------
    | GET SALE DETAIL
    | GET /api/get_sale_detail
    | Headers: Authorization: Bearer <token>
    | Query params: sale_id
    |-----------------------------------------------------------------------*/
    public function get_sale_detail(): void
    {
        $this->require_method('GET');
        $adminId = $this->require_token_user_id();

        $saleId = (int) $this->input_value('sale_id');

        if ($saleId <= 0) {
            $this->send_response(false, 'sale_id is required.', null, 400);
        }

        $sale = $this->Sales_model->get_sale_detail($saleId, $adminId);

        if (empty($sale)) {
            $this->send_response(false, 'Sale not found.', null, 404);
        }

        $adminData = $this->db->where('id', $adminId)->get('users')->row_array();
        $invoiceSettings = $this->db->where('admin_id', $adminId)->get('invoice_settings')->row_array();
        $sale['print_invoice_url'] = base_url('sales/print_invoice/' . $saleId);
        $sale['business_info'] = [
            'name'      => $adminData['business_name'] ?? 'KAUSHIK',
            'phone'     => $adminData['mobile'] ?? $adminData['phone'] ?? '',
            'address'   => $adminData['address'] ?? '',
            'logo_url'  => !empty($adminData['profile_image']) ? base_url('uploads/profile/' . $adminData['profile_image']) : null,
        ];
        $sale['invoice_settings'] = $invoiceSettings ?: [
            'template_id'   => 1,
            'primary_color' => '#0f172a',
            'accent_color'  => '#2563eb',
        ];
        $sale['signature_url'] = !empty($invoiceSettings['signature_image'])
            ? base_url('uploads/signatures/' . $invoiceSettings['signature_image'])
            : null;

        $this->send_response(true, 'Sale details fetched successfully.', $sale);
    }

    /**
     * Check if vendor has an active connected WhatsApp session directly via fast cURL
     */
    private function is_vendor_whatsapp_connected(int $adminId): bool
    {
        $ch = curl_init('https://wa.visiontechnolabs.com/status/' . $adminId);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 2,
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false
        ]);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err || !$res) {
            return false;
        }

        $json = json_decode($res, true);
        if (!is_array($json) || !isset($json['connected'])) {
            return false;
        }

        $c = $json['connected'];
        return ($c === true || $c === 'true' || $c === 1 || $c === 'ready');
    }

    /**
     * Send invoice PDF directly via vendor's connected WhatsApp gateway
     */
    private function send_connected_whatsapp_invoice(int $adminId, string $phone, string $pdfUrl, array $details): bool
    {
        $clean = preg_replace('/\D+/', '', $phone);
        if (strlen($clean) === 10) {
            $clean = '91' . $clean;
        }
        if (strlen($clean) !== 12 || substr($clean, 0, 2) !== '91') {
            return false;
        }

        $businessName = !empty($details['business_name']) ? $details['business_name'] : 'BillBook Store';
        $customerName = !empty($details['customer_name']) ? $details['customer_name'] : 'Valued Customer';
        $invoiceNo    = !empty($details['invoice_no']) ? $details['invoice_no'] : '-';
        $amount       = !empty($details['amount']) ? $details['amount'] : '0.00';

        $caption = "Greetings from {$businessName} 👏\n\n"
            . "Dear {$customerName},\n"
            . "We are pleased to have you as a valued customer.\n\n"
            . "📄 Invoice No: *{$invoiceNo}*\n"
            . "💰 Amount: *₹{$amount}*\n\n"
            . "Please find attached your invoice.\n"
            . "Thank you for your business 🙏";

        $payload = json_encode([
            'userId'   => (string)$adminId,
            'number'   => $clean,
            'document' => $pdfUrl,
            'caption'  => $caption
        ], JSON_UNESCAPED_UNICODE);

        $ch = curl_init('https://wa.visiontechnolabs.com/send-document');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT        => 4,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false
        ]);

        $res  = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $this->last_wa_error = "code={$code} err={$err} res={$res}";

        $json = json_decode($res, true);
        if ($err || $code < 200 || $code >= 300 || empty($json) || empty($json['status'])) {
            log_message('error', "Direct Connected WA Send Error: code={$code} err={$err} res={$res}");
            return false;
        }

        log_message('info', "Direct Connected WA Send OK: admin={$adminId} phone={$clean} res={$res}");
        return true;
    }

    /*-----------------------------------------------------------------------
    | ADD SALE
    | POST /api/add_sale
    | Headers: Authorization: Bearer <token>
    | Body: { "customer_name", "customer_phone", "customer_address", "sale_date", "notes", "items" }
    |-----------------------------------------------------------------------*/
    public function add_sale(): void
    {
        $this->require_method('POST');
        $adminId = $this->require_token_user_id();

        $request = $this->request_data();

        $items = $request['items'] ?? null;
        if (empty($items) || !is_array($items)) {
            $this->send_response(false, 'Items list is required and must be an array.', null, 400);
        }

        $customerPhone = trim((string)($request['customer_phone'] ?? ''));
        if (!empty($customerPhone) && !preg_match('/^[0-9]{10,15}$/', $customerPhone)) {
            $this->send_response(false, 'Invalid phone number format.', null, 400);
        }

        try {
            $saleData = $this->Sales_model->create_sale($adminId, $request);

            $pdfUrl = null;
            $imageUrl = null;
            try {
                $pdfUrl = $this->Sales_model->generate_invoice_pdf($saleData['sale_id'], $adminId);
                $jpgFile = FCPATH . 'uploads/invoices/invoice-' . $saleData['sale_id'] . '.jpg';
                if (file_exists($jpgFile)) {
                    $imageUrl = base_url('uploads/invoices/invoice-' . $saleData['sale_id'] . '.jpg');
                }
            } catch (Exception $e) {
                log_message('error', 'API PDF/Image generation failed: ' . $e->getMessage());
            }

            $sale = $this->Sales_model->get_sale_detail($saleData['sale_id'], $adminId);
            $printInvoiceUrl = base_url('sales/print_invoice/' . $saleData['sale_id']);
            $sale['print_invoice_url'] = $printInvoiceUrl;
            $sale['invoice_image_url'] = $imageUrl;

            $whatsappUrl = $this->build_client_whatsapp_url($sale, $customerPhone);
            $waRoute = 'skipped';
            $cleanPhone = preg_replace('/\D+/', '', $customerPhone);
            if (!empty($cleanPhone) && strlen($cleanPhone) >= 10 && $pdfUrl) {
                try {
                    $userRow = $this->db->select('name, business_name, instagram')->where('id', $adminId)->get('users')->row_array();
                    $bizName = !empty($userRow['business_name']) ? $userRow['business_name'] : ($userRow['name'] ?? 'BillBook Store');
                    $invoiceDetails = [
                        'business_name' => $bizName,
                        'customer_name' => $sale['customer_name'] ?? 'Valued Customer',
                        'invoice_no'    => $sale['invoice_number'] ?? ('INV-' . $saleData['sale_id']),
                        'amount'        => number_format((float)($sale['grand_total'] ?? 0), 2, '.', ''),
                        'instagram'     => $userRow['instagram'] ?? '',
                    ];

                    // Check if vendor WhatsApp is connected
                    $isWaConnected = $this->is_vendor_whatsapp_connected($adminId);

                    if ($isWaConnected) {
                        // ── FLOW 1: Send through Admin's Connected WhatsApp Number ──
                        $sent = $this->send_connected_whatsapp_invoice($adminId, $cleanPhone, $pdfUrl, $invoiceDetails);
                        $waRoute = $sent ? 'connected' : 'failed';
                    } else {
                        // ── FLOW 2: Send through BillBook Official Number (Meta Cloud API) ──
                        try {
                            $this->load->library('whatsapp_sender');
                            $sentOfficial = $this->whatsapp_sender->send_official(
                                $adminId,
                                $cleanPhone,
                                $pdfUrl,
                                array_merge($invoiceDetails, [
                                    'pdf_file'  => 'invoice-' . $saleData['sale_id'] . '.pdf',
                                    'image_url' => $imageUrl ?: '',
                                ])
                            );
                            $waRoute = $sentOfficial ? 'official' : 'failed';
                        } catch (Exception $e) {
                            log_message('error', 'Official WA send in add_sale failed: ' . $e->getMessage());
                            $waRoute = 'failed';
                        }
                    }
                } catch (Exception $e) {
                    log_message('error', 'WA send in add_sale failed: ' . $e->getMessage());
                }
            }

            $sale['whatsapp_url'] = $whatsappUrl;
            $sale['whatsapp_route'] = $waRoute;

            $this->send_response(true, 'Sale created successfully.', [
                'sale' => $sale,
                'invoice_pdf_url' => $pdfUrl,
                'invoice_image_url' => $imageUrl,
                'print_invoice_url' => $printInvoiceUrl,
                'whatsapp_url' => $whatsappUrl,
                'whatsapp_route' => $waRoute
            ], 201);
        } catch (Exception $e) {
            $this->send_response(false, $e->getMessage(), null, 400);
        }
    }

    /*-----------------------------------------------------------------------
    | UPDATE SALE
    | POST /api/update_sale
    | Headers: Authorization: Bearer <token>
    | Body: { "sale_id", "customer_name", "customer_phone", "customer_address", "sale_date", "notes", "items" }
    |-----------------------------------------------------------------------*/
    public function update_sale(): void
    {
        $this->require_method('POST');
        $adminId = $this->require_token_user_id();

        $request = $this->request_data();

        $saleId = (int) ($request['sale_id'] ?? $request['id'] ?? 0);

        if ($saleId <= 0) {
            $this->send_response(false, 'Valid sale_id is required.', null, 400);
        }

        $items = $request['items'] ?? null;
        if (empty($items) || !is_array($items)) {
            $this->send_response(false, 'Items list is required and must be an array.', null, 400);
        }

        $customerPhone = trim((string)($request['customer_phone'] ?? ''));
        if (!empty($customerPhone) && !preg_match('/^[0-9]{10,15}$/', $customerPhone)) {
            $this->send_response(false, 'Invalid phone number format.', null, 400);
        }

        try {
            $saleData = $this->Sales_model->update_sale($saleId, $adminId, $request);

            $pdfUrl = null;
            $imageUrl = null;
            try {
                $pdfUrl = $this->Sales_model->generate_invoice_pdf($saleId, $adminId);
                $jpgFile = FCPATH . 'uploads/invoices/invoice-' . $saleId . '.jpg';
                if (file_exists($jpgFile)) {
                    $imageUrl = base_url('uploads/invoices/invoice-' . $saleId . '.jpg');
                }
            } catch (Exception $e) {
                log_message('error', 'API PDF regeneration failed: ' . $e->getMessage());
            }

            $sale = $this->Sales_model->get_sale_detail($saleId, $adminId);
            $sale['invoice_image_url'] = $imageUrl;

            $this->send_response(true, 'Sale updated successfully.', [
                'sale' => $sale,
                'invoice_pdf_url' => $pdfUrl,
                'invoice_image_url' => $imageUrl,
                'print_invoice_url' => base_url('sales/print_invoice/' . $saleId)
            ]);
        } catch (Exception $e) {
            $this->send_response(false, $e->getMessage(), null, 400);
        }
    }

    /*-----------------------------------------------------------------------
    | DELETE SALE
    | POST /api/delete_sale
    | Headers: Authorization: Bearer <token>
    | Body: { "sale_id" }
    |-----------------------------------------------------------------------*/
    public function delete_sale(): void
    {
        $this->require_method('POST');
        $adminId = $this->require_token_user_id();

        $request = $this->request_data();
        $saleId = (int) ($request['sale_id'] ?? $request['id'] ?? 0);

        if ($saleId <= 0) {
            $this->send_response(false, 'Valid sale_id is required.', null, 400);
        }

        try {
            $this->Sales_model->delete_sale($saleId, $adminId);
            $this->send_response(true, 'Sale deleted and stock restored successfully.');
        } catch (Exception $e) {
            $this->send_response(false, $e->getMessage(), null, 400);
        }
    }

    /*=======================================================================
    | INVOICE TEMPLATE SETTINGS ENDPOINTS
    |=======================================================================*/

    /*-----------------------------------------------------------------------
    | GET INVOICE SETTINGS
    | GET /api/get_invoice_settings
    | Headers: Authorization: Bearer <token>
    |-----------------------------------------------------------------------*/
    public function get_invoice_settings(): void
    {
        $this->require_method('GET');
        $adminId = $this->require_token_user_id();

        $settings = $this->db
            ->where('admin_id', $adminId)
            ->get('invoice_settings')
            ->row_array();

        if (empty($settings)) {
            $settings = [
                'template_id'     => 1,
                'primary_color'   => '#0f172a',
                'accent_color'    => '#2563eb',
                'signature_image' => null,
            ];
        }

        $settings['signature_url'] = !empty($settings['signature_image'])
            ? base_url('uploads/signatures/' . $settings['signature_image'])
            : null;

        $this->send_response(true, 'Invoice settings fetched successfully.', $settings);
    }

    /*-----------------------------------------------------------------------
    | SAVE INVOICE SETTINGS
    | POST /api/save_invoice_settings
    | Headers: Authorization: Bearer <token>
    | Body: { "template_id", "primary_color", "accent_color" }
    |-----------------------------------------------------------------------*/
    public function save_invoice_settings(): void
    {
        $this->require_method('POST');
        $adminId = $this->require_token_user_id();

        $templateId   = (int) $this->input_value('template_id', '1');
        $primaryColor = $this->input_value('primary_color', '#0f172a');
        $accentColor  = $this->input_value('accent_color', '#2563eb');

        if ($templateId < 1) {
            $templateId = 1;
        }

        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $primaryColor)) {
            $primaryColor = '#0f172a';
        }

        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $accentColor)) {
            $accentColor = '#2563eb';
        }

        $exists = $this->db
            ->where('admin_id', $adminId)
            ->count_all_results('invoice_settings') > 0;

        $settingsData = [
            'template_id'   => $templateId,
            'primary_color' => $primaryColor,
            'accent_color'  => $accentColor,
        ];

        if ($exists) {
            $this->db->where('admin_id', $adminId)->update('invoice_settings', $settingsData);
        } else {
            $settingsData['admin_id'] = $adminId;
            $this->db->insert('invoice_settings', $settingsData);
        }

        $settings = $this->db
            ->where('admin_id', $adminId)
            ->get('invoice_settings')
            ->row_array();

        $settings['signature_url'] = !empty($settings['signature_image'])
            ? base_url('uploads/signatures/' . $settings['signature_image'])
            : null;

        $this->send_response(true, 'Invoice settings updated successfully.', $settings);
    }

    /*-----------------------------------------------------------------------
    | UPLOAD SIGNATURE
    | POST /api/upload_signature
    | Headers: Authorization: Bearer <token>
    | Files: signature_image
    |-----------------------------------------------------------------------*/
    public function upload_signature(): void
    {
        $this->require_method('POST');
        $adminId = $this->require_token_user_id();

        if (empty($_FILES['signature_image']['name'])) {
            $this->send_response(false, 'signature_image file is required.', null, 400);
        }

        $uploadPath = FCPATH . 'uploads/signatures/';
        if (!is_dir($uploadPath)) {
            mkdir($uploadPath, 0777, true);
        }

        $config = [
            'upload_path'   => $uploadPath,
            'allowed_types' => 'jpg|jpeg|png',
            'max_size'      => 512,
            'file_name'     => 'sig_' . $adminId . '_' . time()
        ];

        $this->load->library('upload');
        $this->upload->initialize($config);

        if (!$this->upload->do_upload('signature_image')) {
            $this->send_response(false, strip_tags($this->upload->display_errors('', '')), null, 400);
        }

        $uploadData = $this->upload->data();
        $fileName = $uploadData['file_name'];

        $old = $this->db
            ->select('signature_image')
            ->where('admin_id', $adminId)
            ->get('invoice_settings')
            ->row_array();

        if (!empty($old['signature_image'])) {
            $oldPath = FCPATH . 'uploads/signatures/' . $old['signature_image'];
            if (file_exists($oldPath)) {
                @unlink($oldPath);
            }
        }

        $exists = $this->db
            ->where('admin_id', $adminId)
            ->count_all_results('invoice_settings') > 0;

        if ($exists) {
            $this->db->where('admin_id', $adminId)->update('invoice_settings', [
                'signature_image' => $fileName,
            ]);
        } else {
            $this->db->insert('invoice_settings', [
                'admin_id'        => $adminId,
                'template_id'     => 1,
                'primary_color'   => '#0f172a',
                'accent_color'    => '#2563eb',
                'signature_image' => $fileName,
            ]);
        }

        $settings = $this->db
            ->where('admin_id', $adminId)
            ->get('invoice_settings')
            ->row_array();

        $settings['signature_url'] = base_url('uploads/signatures/' . $fileName);

        $this->send_response(true, 'Signature uploaded successfully.', $settings);
    }

    /*-----------------------------------------------------------------------
    | REMOVE SIGNATURE
    | POST /api/remove_signature
    | Headers: Authorization: Bearer <token>
    |-----------------------------------------------------------------------*/
    public function remove_signature(): void
    {
        $this->require_method('POST');
        $adminId = $this->require_token_user_id();

        $old = $this->db
            ->select('signature_image')
            ->where('admin_id', $adminId)
            ->get('invoice_settings')
            ->row_array();

        if (!empty($old['signature_image'])) {
            $path = FCPATH . 'uploads/signatures/' . $old['signature_image'];
            if (file_exists($path)) {
                @unlink($path);
            }
        }

        $this->db->where('admin_id', $adminId)->update('invoice_settings', [
            'signature_image' => null,
        ]);

        $settings = $this->db
            ->where('admin_id', $adminId)
            ->get('invoice_settings')
            ->row_array();

        if (empty($settings)) {
            $settings = [
                'template_id'     => 1,
                'primary_color'   => '#0f172a',
                'accent_color'    => '#2563eb',
                'signature_image' => null,
            ];
        }

        $settings['signature_url'] = null;

        $this->send_response(true, 'Signature removed successfully.', $settings);
    }

    /*-----------------------------------------------------------------------
    | GET INVOICE TEMPLATES
    | GET /api/get_invoice_templates
    | Headers: Authorization: Bearer <token>
    |-----------------------------------------------------------------------*/
    public function get_invoice_templates(): void
    {
        $this->require_method('GET');
        $adminId = $this->require_token_user_id();

        $defaultTemplates = [
            [
                'id' => 1,
                'name' => 'Minimalist Slate',
                'description' => 'A clean, typography-focused template suited for professional billing.',
                'primaryColor' => '#4F46E5',
                'accentColor' => '#6366F1',
                'textColor' => '#1F2937',
                'font' => 'Poppins',
                'layout' => 'minimal',
                'logoPosition' => 'left',
                'thumbnail' => 'minimal',
                'isCustom' => false
            ],
            [
                'id' => 2,
                'name' => 'Professional Teal',
                'description' => 'A structured classic theme with a prominent teal banner and clean grids.',
                'primaryColor' => '#0D9488',
                'accentColor' => '#0F766E',
                'textColor' => '#1F2937',
                'font' => 'Inter',
                'layout' => 'classic',
                'logoPosition' => 'right',
                'thumbnail' => 'classic',
                'isCustom' => false
            ],
            [
                'id' => 3,
                'name' => 'Modern Coral',
                'description' => 'Vibrant, styled headers with unique design touches and angled accents.',
                'primaryColor' => '#F43F5E',
                'accentColor' => '#E11D48',
                'textColor' => '#1F2937',
                'font' => 'Outfit',
                'layout' => 'creative',
                'logoPosition' => 'left',
                'thumbnail' => 'creative',
                'isCustom' => false
            ],
            [
                'id' => 4,
                'name' => 'Compact Retail',
                'description' => 'Highly dense layout optimized to fit maximum line items on a single sheet.',
                'primaryColor' => '#1E293B',
                'accentColor' => '#334155',
                'textColor' => '#1F2937',
                'font' => 'Roboto',
                'layout' => 'compact',
                'logoPosition' => 'left',
                'thumbnail' => 'compact',
                'isCustom' => false
            ],
            [
                'id' => 5,
                'name' => 'Elegant Indigo',
                'description' => 'Features indigo-to-cyan gradient headers for modern businesses and tech firms.',
                'primaryColor' => '#4F46E5',
                'accentColor' => '#06B6D4',
                'textColor' => '#1F2937',
                'font' => 'Poppins',
                'layout' => 'gradient',
                'logoPosition' => 'left',
                'thumbnail' => 'gradient',
                'isCustom' => false
            ],
            [
                'id' => 6,
                'name' => 'Thermal Receipt',
                'description' => 'A 80mm dotted roll theme ideal for quick retail checkouts and point-of-sale bills.',
                'primaryColor' => '#374151',
                'accentColor' => '#6B7280',
                'textColor' => '#1F2937',
                'font' => 'Courier New',
                'layout' => 'receipt',
                'logoPosition' => 'left',
                'thumbnail' => 'receipt',
                'isCustom' => false
            ]
        ];

        $dbCustom = $this->db
            ->where('admin_id', $adminId)
            ->get('invoice_templates')
            ->result_array();

        foreach ($dbCustom as $row) {
            $defaultTemplates[] = [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'description' => $row['description'],
                'primaryColor' => $row['primary_color'],
                'accentColor' => $row['accent_color'],
                'textColor' => $row['text_color'],
                'font' => $row['font'],
                'layout' => $row['layout'],
                'logoPosition' => $row['logo_position'],
                'thumbnail' => $row['layout'],
                'isCustom' => true
            ];
        }

        $this->send_response(true, 'Invoice templates fetched successfully.', $defaultTemplates);
    }

    /*-----------------------------------------------------------------------
    | ADD INVOICE TEMPLATE
    | POST /api/add_invoice_template
    | Headers: Authorization: Bearer <token>
    |-----------------------------------------------------------------------*/
    public function add_invoice_template(): void
    {
        $this->require_method('POST');
        $adminId = $this->require_token_user_id();

        $name = trim((string) $this->input_value('name'));
        $description = trim((string) $this->input_value('description'));
        $primaryColor = trim((string) $this->input_value('primaryColor', '#4F46E5'));
        $accentColor = trim((string) $this->input_value('accentColor', '#10B981'));
        $textColor = trim((string) $this->input_value('textColor', '#1F2937'));
        $font = trim((string) $this->input_value('font', 'Poppins'));
        $layout = trim((string) $this->input_value('layout', 'minimal'));
        $logoPosition = trim((string) $this->input_value('logoPosition', 'left'));

        if (empty($name)) {
            $this->send_response(false, 'Template name is required.', null, 400);
        }

        $insertData = [
            'admin_id' => $adminId,
            'name' => $name,
            'description' => $description,
            'primary_color' => $primaryColor,
            'accent_color' => $accentColor,
            'text_color' => $textColor,
            'font' => $font,
            'layout' => $layout,
            'logo_position' => $logoPosition,
            'is_custom' => 1
        ];

        $this->db->insert('invoice_templates', $insertData);
        $insertId = $this->db->insert_id();

        $inserted = [
            'id' => $insertId,
            'name' => $name,
            'description' => $description,
            'primaryColor' => $primaryColor,
            'accentColor' => $accentColor,
            'textColor' => $textColor,
            'font' => $font,
            'layout' => $layout,
            'logoPosition' => $logoPosition,
            'thumbnail' => $layout,
            'isCustom' => true
        ];

        $this->send_response(true, 'Custom template created successfully.', $inserted);
    }

    /*-----------------------------------------------------------------------
    | DELETE INVOICE TEMPLATE
    | POST /api/delete_invoice_template
    | Headers: Authorization: Bearer <token>
    |-----------------------------------------------------------------------*/
    public function delete_invoice_template(): void
    {
        $this->require_method('POST');
        $adminId = $this->require_token_user_id();

        $id = (int) $this->input_value('id');

        $exists = $this->db
            ->where('id', $id)
            ->where('admin_id', $adminId)
            ->where('is_custom', 1)
            ->count_all_results('invoice_templates') > 0;

        if (!$exists) {
            $this->send_response(false, 'Template not found or not customizable.', null, 404);
        }

        $this->db
            ->where('id', $id)
            ->where('admin_id', $adminId)
            ->delete('invoice_templates');

        $this->send_response(true, 'Custom template deleted successfully.', ['id' => $id]);
    }

    /*-----------------------------------------------------------------------
    | GET DASHBOARD DATA
    | GET /api/dashboard
    | Headers: Authorization: Bearer <token>
    | Query params: filter (day/week/month/year), from_date, to_date, month_picker (YYYY-MM), year_picker (YYYY)
    |-----------------------------------------------------------------------*/
    public function dashboard(): void
    {
        $this->require_method('GET');
        $adminId = $this->require_token_user_id(false);

        // ── Read filter inputs ─────────────────────────────────────────────
        $filter      = trim((string) ($this->input_value('filter')));
        $monthPicker = trim((string) ($this->input_value('month_picker'))); // "YYYY-MM"
        $yearPicker  = (int) ($this->input_value('year_picker'));

        $rawFrom = trim((string) ($this->input_value('from_date') ?: $this->input_value('from')));
        $rawTo   = trim((string) ($this->input_value('to_date') ?: $this->input_value('to')));

        $fromDate = '';
        if (!empty($rawFrom)) {
            $ts = strtotime(str_replace('/', '-', $rawFrom));
            if ($ts !== false) {
                $fromDate = date('Y-m-d', $ts);
            }
        }

        $toDate = '';
        if (!empty($rawTo)) {
            $ts = strtotime(str_replace('/', '-', $rawTo));
            if ($ts !== false) {
                $toDate = date('Y-m-d', $ts);
            }
        }

        if (!in_array($filter, ['day', 'week', 'month', 'year', 'custom'], true)) {
            $filter = 'day';
        }

        // Resolve active mode
        if (!empty($fromDate) || !empty($toDate)) {
            $activeMode = 'custom_range';
            $filter     = 'custom';
        } elseif (!empty($monthPicker) && preg_match('/^\d{4}-\d{2}$/', $monthPicker)) {
            $activeMode = 'custom_month';
        } elseif ($yearPicker >= 2000 && $yearPicker <= 2100) {
            $activeMode = 'custom_year';
        } else {
            $activeMode = $filter;
        }

        // ── Product count (always total active — no date filter) ───────────
        $productCount = $this->db
            ->where('admin_id', $adminId)
            ->where('isActive', 1)
            ->count_all_results('product');

        // ── Customer count (filtered) ──────────────────────────────────────
        $custQ = $this->db->where('admin_id', $adminId)->where('isActive', 1);
        $this->apply_date_filter($custQ, $activeMode, 'created_on', $monthPicker, $yearPicker, $fromDate, $toDate);
        $customerCount = $custQ->count_all_results('customers');

        // ── Total Sales — TODAY only ───────────────────────────────────────
        $todaySalesRow   = $this->db
            ->select('COALESCE(SUM(grand_total), 0) AS total_sales', false)
            ->from('sales')
            ->where('admin_id', $adminId)
            ->where('DATE(sale_date)', date('Y-m-d'))
            ->get()->row_array();
        $todayTotalSales = (float) ($todaySalesRow['total_sales'] ?? 0);

        // ── Total Profit — TODAY only ──────────────────────────────────────
        $todayProfitRow = $this->db
            ->select('COALESCE(SUM(si.line_total - (COALESCE(NULLIF(si.purchase_price, 0), p.purchase_price, 0) * si.quantity)), 0) AS profit', false)
            ->from('sale_items si')
            ->join('sales s', 's.id = si.sale_id')
            ->join('product p', 'p.id = si.product_id', 'left')
            ->where('s.admin_id', $adminId)
            ->where('DATE(s.sale_date)', date('Y-m-d'))
            ->get()->row_array();
        $todayTotalProfit = (float) ($todayProfitRow['profit'] ?? 0);

        // ── Filtered Total Sales (for the active period/custom range) ──────
        $salesQ = $this->db
            ->select('COALESCE(SUM(grand_total), 0) AS total_sales', false)
            ->from('sales')
            ->where('admin_id', $adminId);
        $this->apply_date_filter($salesQ, $activeMode, 'sale_date', $monthPicker, $yearPicker, $fromDate, $toDate);
        $filteredSalesRow   = $salesQ->get()->row_array();
        $filteredTotalSales = (float) ($filteredSalesRow['total_sales'] ?? 0);

        // ── Filtered Total Profit (for the active period/custom range) ─────
        $profitQ = $this->db
            ->select('COALESCE(SUM(si.line_total - (COALESCE(NULLIF(si.purchase_price, 0), p.purchase_price, 0) * si.quantity)), 0) AS profit', false)
            ->from('sale_items si')
            ->join('sales s', 's.id = si.sale_id')
            ->join('product p', 'p.id = si.product_id', 'left')
            ->where('s.admin_id', $adminId);
        $this->apply_date_filter($profitQ, $activeMode, 's.sale_date', $monthPicker, $yearPicker, $fromDate, $toDate);
        $profitRow           = $profitQ->get()->row_array();
        $filteredTotalProfit = (float) ($profitRow['profit'] ?? 0);

        // ── Total Purchase (filtered) ──────────────────────────────────────
        $purchQ = $this->db
            ->select('COALESCE(SUM(purchase_price * quantity), 0) AS total_purchase', false)
            ->where('admin_id', $adminId)
            ->where('isActive', 1);
        $this->apply_date_filter($purchQ, $activeMode, 'created_on', $monthPicker, $yearPicker, $fromDate, $toDate);
        $purchRow              = $purchQ->get('product')->row_array();
        $filteredTotalPurchase = (float) ($purchRow['total_purchase'] ?? 0);

        // ── Low Stock (always qty <= 5 — no date filter) ───────────────────
        $lowStockProducts = $this->db
            ->select('product.*, category.name AS category_name, category.isActive AS category_is_active')
            ->from('product')
            ->join('category', 'category.id = product.category_id', 'left')
            ->where('product.admin_id', $adminId)
            ->where('product.isActive', 1)
            ->where('product.quantity <=', 5)
            ->order_by('product.quantity', 'ASC')
            ->order_by('product.id', 'DESC')
            ->get()
            ->result_array();

        foreach ($lowStockProducts as &$prod) {
            $prod = $this->format_product_row($prod);
        }
        unset($prod);

        // ── Recent Sales (always latest 5) ────────────────────────────────
        $recentSales = $this->db
            ->select('sales.id, sales.invoice_number, sales.grand_total, sales.sale_date, sales.status, customers.name AS customer_name, customers.phone AS customer_phone')
            ->from('sales')
            ->join('customers', 'customers.id = sales.customer_id', 'left')
            ->where('sales.admin_id', $adminId)
            ->order_by('sales.id', 'DESC')
            ->limit(5)
            ->get()
            ->result_array();

        // ── Human-readable filter label ────────────────────────────────────
        $filterLabels = [
            'day'   => 'Today',
            'week'  => 'This Week',
            'month' => 'This Month',
            'year'  => 'This Year',
        ];

        if ($activeMode === 'custom_range') {
            if (!empty($fromDate) && !empty($toDate)) {
                $filterLabel = date('d M Y', strtotime($fromDate)) . ' to ' . date('d M Y', strtotime($toDate));
            } elseif (!empty($fromDate)) {
                $filterLabel = 'From ' . date('d M Y', strtotime($fromDate));
            } elseif (!empty($toDate)) {
                $filterLabel = 'Until ' . date('d M Y', strtotime($toDate));
            } else {
                $filterLabel = 'Custom Date Range';
            }
        } elseif ($activeMode === 'custom_month' && !empty($monthPicker)) {
            $filterLabel = date('F Y', strtotime($monthPicker . '-01'));
        } elseif ($activeMode === 'custom_year' && $yearPicker) {
            $filterLabel = 'Year ' . $yearPicker;
        } else {
            $filterLabel = $filterLabels[$filter] ?? 'Today';
        }

        // ── Chart Data ─────────────────────────────────────────────────────
        // ── Sales per day ──────────────────────────────────────────────────
        $sQ = $this->db->from('sales')->where('admin_id', $adminId);
        $this->apply_date_filter($sQ, $activeMode, 'sale_date', $monthPicker, $yearPicker, $fromDate, $toDate);
        $salesRows = $sQ
            ->select('DATE(sale_date) AS date, SUM(grand_total) AS total')
            ->group_by('DATE(sale_date)')
            ->order_by('date', 'ASC')
            ->get()
            ->result_array();

        // ── Profit per day ─────────────────────────────────────────────────
        $pQ = $this->db
            ->from('sale_items si')
            ->join('sales s', 's.id = si.sale_id')
            ->where('s.admin_id', $adminId);
        $this->apply_date_filter($pQ, $activeMode, 's.sale_date', $monthPicker, $yearPicker, $fromDate, $toDate);
        $profitRows = $pQ
            ->join('product p', 'p.id = si.product_id', 'left')
            ->select('DATE(s.sale_date) AS date, 
                SUM(si.line_total - (COALESCE(NULLIF(si.purchase_price, 0), p.purchase_price, 0) * si.quantity)) AS profit')
            ->group_by('DATE(s.sale_date)')
            ->order_by('date', 'ASC')
            ->get()
            ->result_array();

        // Index profit by date for fast lookup
        $profitByDate = [];
        foreach ($profitRows as $row) {
            $profitByDate[$row['date']] = (float) $row['profit'];
        }

        $labels = $salesValues = $profitValues = [];
        foreach ($salesRows as $row) {
            $labels[]       = date('d M', strtotime($row['date']));
            $salesValues[]  = (float) $row['total'];
            $profitValues[] = $profitByDate[$row['date']] ?? 0.0;
        }

        $chartData = [
            'labels'       => $labels,
            'sales_values' => $salesValues,
            'profit_values' => $profitValues,
            'total_sales'  => array_sum($salesValues),
            'total_profit' => array_sum($profitValues),
        ];

        // ── Final output structure ─────────────────────────────────────────
        $response = [
            'filter'                  => $filter,
            'active_mode'             => $activeMode,
            'filter_label'            => $filterLabel,
            'from_date'               => $fromDate ?: null,
            'to_date'                 => $toDate ?: null,
            'month_picker'            => $monthPicker,
            'year_picker'             => $yearPicker ?: null,
            'product_count'           => $productCount,
            'customer_count'          => $customerCount,
            'today_total_sales'       => $todayTotalSales,
            'today_total_profit'      => $todayTotalProfit,
            'filtered_total_sales'    => $filteredTotalSales,
            'filtered_total_profit'   => $filteredTotalProfit,
            'filtered_total_purchase' => $filteredTotalPurchase,
            'low_stock_count'         => count($lowStockProducts),
            'low_stock_products'      => $lowStockProducts,
            'recent_sales'            => $recentSales,
            'chart_data'              => $chartData,
            'subscription'            => $this->Subscription_model->get_user_subscription($adminId),
        ];

        $this->send_response(true, 'Dashboard data fetched successfully.', $response);
    }

    private function apply_date_filter($q, string $mode, string $col, string $monthPicker = '', int $yearPicker = 0, string $fromDate = '', string $toDate = ''): void
    {
        switch ($mode) {
            case 'day':
                $q->where("DATE($col)", date('Y-m-d'));
                break;

            case 'week':
                $q->where("DATE($col) >=", date('Y-m-d', strtotime('-6 days')));
                break;

            case 'month':
                $q->where("MONTH($col)", date('m'));
                $q->where("YEAR($col)",  date('Y'));
                break;

            case 'year':
                $q->where("YEAR($col)", date('Y'));
                break;

            case 'custom_month':
                if (!empty($monthPicker) && preg_match('/^(\d{4})-(\d{2})$/', $monthPicker, $m)) {
                    $q->where("MONTH($col)", (int) $m[2]);
                    $q->where("YEAR($col)",  (int) $m[1]);
                }
                break;

            case 'custom_year':
                if ($yearPicker >= 2000 && $yearPicker <= 2100) {
                    $q->where("YEAR($col)", $yearPicker);
                }
                break;

            case 'custom_range':
                if (!empty($fromDate)) {
                    $q->where("DATE($col) >=", $fromDate);
                }
                if (!empty($toDate)) {
                    $q->where("DATE($col) <=", $toDate);
                }
                break;
        }
    }

    /*=======================================================================
    | WHATSAPP CONNECT & DISPATCH ENDPOINTS
    |=======================================================================*/

    /*-----------------------------------------------------------------------
    | GET WHATSAPP STATUS
    | GET /api/whatsapp-status or /api/whatsapp/status
    |-----------------------------------------------------------------------*/
    public function whatsapp_status(): void
    {
        $this->require_method('GET');
        $adminId = $this->require_token_user_id();

        $connectUrl = 'https://billbook.moneymitraa.com/whatsapp';
        $url = 'https://wa.visiontechnolabs.com/status/' . (int) $adminId;

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 6);
        $response = curl_exec($ch);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError || $response === false) {
            $this->send_response(false, 'Unable to connect to WhatsApp service gateway.', [
                'connected'   => false,
                'connect_url' => $connectUrl
            ], 502);
            return;
        }

        $data = json_decode($response, true);
        $rawConnected = $data['connected'] ?? false;
        $isConnected = ($rawConnected === true || $rawConnected === 'true' || $rawConnected === 1 || $rawConnected === 'ready');

        $this->send_response(true, 'WhatsApp status retrieved successfully.', [
            'connected'   => $isConnected,
            'connect_url' => $connectUrl,
            'details'     => $data
        ]);
    }

    /*-----------------------------------------------------------------------
    | GET WHATSAPP QR CODE
    | GET /api/whatsapp-qr or /api/whatsapp/qr
    |-----------------------------------------------------------------------*/
    public function whatsapp_qr(): void
    {
        $this->require_method('GET');
        $adminId = $this->require_token_user_id();

        $connectUrl = 'https://billbook.moneymitraa.com/whatsapp';
        $url = 'https://wa.visiontechnolabs.com/qr/' . (int) $adminId;

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 8);
        $response = curl_exec($ch);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError || $response === false) {
            $this->send_response(false, 'Failed to fetch QR code from WhatsApp gateway.', [
                'qr'          => null,
                'connected'   => false,
                'connect_url' => $connectUrl
            ], 502);
            return;
        }

        $data = json_decode($response, true);
        $rawConnected = $data['connected'] ?? false;
        $isConnected = ($rawConnected === true || $rawConnected === 'true' || $rawConnected === 1 || $rawConnected === 'ready');

        $this->send_response(true, 'WhatsApp QR code retrieved.', [
            'qr'          => $data['qr'] ?? '',
            'connected'   => $isConnected,
            'connect_url' => $connectUrl
        ]);
    }

    /*-----------------------------------------------------------------------
    | GET / REQUEST WHATSAPP PAIRING CODE (DEPRECATED - DIRECTED TO WEB)
    | POST /api/whatsapp-pairing-code or /api/whatsapp/pairing-code
    |-----------------------------------------------------------------------*/
    public function whatsapp_pairing_code(): void
    {
        $connectUrl = 'https://billbook.moneymitraa.com/whatsapp';
        $this->send_response(false, 'Pairing code is discontinued. Please connect via WhatsApp Web.', [
            'connect_url' => $connectUrl
        ], 410);
    }

    /*-----------------------------------------------------------------------
    | LOGOUT / DISCONNECT WHATSAPP
    | POST /api/whatsapp-logout or /api/whatsapp/logout
    |-----------------------------------------------------------------------*/
    public function whatsapp_logout(): void
    {
        $this->require_method('POST');
        $adminId = $this->require_token_user_id();

        $url = 'https://wa.visiontechnolabs.com/logout/' . (int) $adminId;

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false
        ]);
        $response = curl_exec($ch);
        curl_close($ch);

        $this->send_response(true, 'WhatsApp disconnected successfully.', [
            'connected' => false,
            'status'    => 'disconnected'
        ]);
    }

    /*-----------------------------------------------------------------------
    | SEND INVOICE VIA WHATSAPP
    | POST /api/send-invoice-whatsapp
    | Body: { "sale_id": 123, "phone": "optional custom phone" }
    |-----------------------------------------------------------------------*/
    public function send_invoice_whatsapp(): void
    {
        $this->require_method('POST');
        $adminId = $this->require_token_user_id();

        $request = $this->request_data();
        $saleId = (int) ($request['sale_id'] ?? $request['id'] ?? 0);

        if ($saleId <= 0) {
            $this->send_response(false, 'Valid sale_id is required.', null, 400);
            return;
        }

        $sale = $this->Sales_model->get_sale_detail($saleId, $adminId);
        if (!$sale) {
            $this->send_response(false, 'Sale not found.', null, 404);
            return;
        }

        $phone = trim((string) ($request['phone'] ?? $sale['customer_phone'] ?? ''));
        $cleanPhone = preg_replace('/\D+/', '', $phone);
        if (empty($cleanPhone) || strlen($cleanPhone) < 10) {
            $this->send_response(false, 'Customer has no valid 10-digit phone number.', null, 422);
            return;
        }

        // Ensure PDF exists or generate it
        $pdfUrl = base_url('uploads/invoices/invoice-' . $saleId . '.pdf');
        $pdfPath = FCPATH . 'uploads/invoices/invoice-' . $saleId . '.pdf';
        if (!file_exists($pdfPath)) {
            try {
                $pdfUrl = $this->Sales_model->generate_invoice_pdf($saleId, $adminId);
            } catch (Exception $e) {
                log_message('error', 'PDF generation failed for WA: ' . $e->getMessage());
            }
        }

        // Generate whatsapp direct URL
        $whatsappUrl = $this->build_client_whatsapp_url($sale, $phone);

        $userRow = $this->db->select('name, business_name, instagram, mobile')->where('id', $adminId)->get('users')->row_array();
        $bizName = !empty($userRow['business_name']) ? $userRow['business_name'] : ($userRow['name'] ?? 'BillBook Store');
        $customerName = trim((string)($sale['customer_name'] ?? 'Valued Customer'));
        $grandTotal = (float)($sale['grand_total'] ?? 0);

        $invoiceDetails = [
            'business_name' => $bizName,
            'customer_name' => $customerName,
            'invoice_no'    => (string)($sale['invoice_number'] ?? ('INV-' . $saleId)),
            'amount'        => number_format($grandTotal, 2, '.', ''),
            'instagram'     => $userRow['instagram'] ?? '',
        ];

        // Check if vendor WhatsApp is connected
        $isWaConnected = $this->is_vendor_whatsapp_connected($adminId);

        if ($isWaConnected) {
            // ── FLOW 1: Send through Admin's Connected WhatsApp Number ──
            $sent = $this->send_connected_whatsapp_invoice($adminId, $cleanPhone, $pdfUrl, $invoiceDetails);
            $route = $sent ? 'connected' : 'failed';
        } else {
            // ── FLOW 2: Send through BillBook Official Number (Meta Cloud API) ──
            try {
                $this->load->library('whatsapp_sender');
                $sentOfficial = $this->whatsapp_sender->send_official(
                    $adminId,
                    $cleanPhone,
                    $pdfUrl,
                    array_merge($invoiceDetails, [
                        'pdf_file'  => 'invoice-' . $saleId . '.pdf',
                        'image_url' => '',
                    ])
                );
                $route = $sentOfficial ? 'official' : 'failed';
            } catch (Exception $e) {
                log_message('error', 'Official WA send in send_invoice_whatsapp failed: ' . $e->getMessage());
                $route = 'failed';
            }
        }

        $isSent = in_array($route, ['connected', 'official'], true);

        $this->send_response(true, $isSent ? 'Invoice sent via WhatsApp (' . $route . ').' : 'WhatsApp attempt completed (' . $route . ').', [
            'route'          => $route,
            'is_sent'        => $isSent,
            'whatsapp_url'   => $whatsappUrl,
            'customer_phone' => $cleanPhone,
            'invoice_number' => $sale['invoice_number'] ?? '',
            'wa_debug'       => $this->last_wa_error ?? null
        ]);
    }

    public function build_client_whatsapp_url(array $sale, string $rawPhone = ''): string
    {
        $phone = preg_replace('/\D+/', '', $rawPhone ?: (string) ($sale['customer_phone'] ?? ''));
        if (empty($phone)) return '';
        if (strlen($phone) === 10) $phone = '91' . $phone;

        $customerName = trim((string) ($sale['customer_name'] ?? 'Customer'));
        $invoiceNumber = (string) ($sale['invoice_number'] ?? '');
        $invoiceAmount = number_format((float) ($sale['grand_total'] ?? 0), 2);
        $invoiceUrl = base_url('sales/print_invoice/' . (int)($sale['id'] ?? 0));

        $message =
            "Hi {$customerName},\n\n" .
            "Your invoice {$invoiceNumber} is ready.\n" .
            "Amount: Rs. {$invoiceAmount}\n\n" .
            "View Invoice:\n{$invoiceUrl}\n\n" .
            "Thank you for your business 🙏";

        return 'https://api.whatsapp.com/send?phone=' . $phone . '&text=' . rawurlencode($message);
    }

    /*=======================================================================
    | SUBSCRIPTION PLANS & RAZORPAY PAYMENT ENDPOINTS
    |=======================================================================*/

    private function optional_token_user_id(): int
    {
        $header = $this->input->get_request_header('Authorization', true);
        if (!$header || !preg_match('/Bearer\s(\S+)/', $header, $matches)) {
            $cookieToken = $_COOKIE['bb_auth_token'] ?? (string) ($this->input->cookie('bb_auth_token') ?: '');
            if (empty($cookieToken)) {
                return 0;
            }
            $token = $cookieToken;
        } else {
            $token = $matches[1];
        }

        try {
            $decoded = JWT::decode($token, new Key($this->jwt_secret, 'HS256'));
            $userId = (int) ($decoded->data->id ?? 0);
            if ($userId <= 0) {
                return 0;
            }
            $user = $this->db->get_where('users', ['id' => $userId, 'isActive' => 1])->row();
            return $user ? $userId : 0;
        } catch (Exception $e) {
            return 0;
        }
    }

    private function razorpay_config(): array
    {
        $this->config->load('razorpay', FALSE, TRUE);
        return [
            'key_id'       => (string) ($this->config->item('razorpay_key_id') ?: ''),
            'key_secret'   => (string) ($this->config->item('razorpay_key_secret') ?: ''),
            'currency'     => (string) ($this->config->item('razorpay_currency') ?: 'INR'),
            'company_name' => (string) ($this->config->item('razorpay_company_name') ?: 'VISION TECHNOLABS'),
            'logo_url'     => (string) ($this->config->item('razorpay_logo_url') ?: ''),
            'theme_color'  => (string) ($this->config->item('razorpay_theme_color') ?: '#2563eb'),
            'test_mode'    => (bool) $this->config->item('razorpay_test_mode'),
            'test_amount'  => (float) ($this->config->item('razorpay_test_amount') ?: 1),
        ];
    }

    private function razorpay_api_request(string $method, string $path, ?array $payload = null): array
    {
        $cfg = $this->razorpay_config();
        if (empty($cfg['key_id']) || empty($cfg['key_secret'])) {
            return ['ok' => false, 'code' => 500, 'error' => 'Razorpay keys are not configured.', 'data' => null];
        }

        $url = 'https://api.razorpay.com/v1/' . ltrim($path, '/');
        $ch = curl_init($url);

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD        => $cfg['key_id'] . ':' . $cfg['key_secret'],
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        ];

        if (strtoupper($method) === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = json_encode($payload ?: []);
        }

        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($err || $raw === false) {
            return ['ok' => false, 'code' => 502, 'error' => $err ?: 'Razorpay network error', 'data' => null];
        }

        $decoded = json_decode($raw, true);
        if ($httpCode < 200 || $httpCode >= 300 || !is_array($decoded)) {
            $errMsg = $decoded['error']['description'] ?? ($decoded['error']['reason'] ?? 'Razorpay API failed');
            return ['ok' => false, 'code' => $httpCode ?: 500, 'error' => $errMsg, 'data' => $decoded];
        }

        return ['ok' => true, 'code' => $httpCode, 'error' => null, 'data' => $decoded];
    }

    private function make_checkout_token(string $orderId, int $userId): string
    {
        $exp = time() + 3600;
        $payload = base64_encode(json_encode([
            'order_id' => $orderId,
            'user_id'  => $userId,
            'exp'      => $exp,
        ]));
        $sig = hash_hmac('sha256', $payload, $this->jwt_secret);
        return $payload . '.' . $sig;
    }

    private function verify_checkout_token(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return null;
        }
        $expected = hash_hmac('sha256', $parts[0], $this->jwt_secret);
        if (!hash_equals($expected, $parts[1])) {
            return null;
        }
        $data = json_decode((string) base64_decode($parts[0]), true);
        if (!is_array($data) || empty($data['order_id']) || empty($data['user_id'])) {
            return null;
        }
        if ((int) ($data['exp'] ?? 0) < time()) {
            return null;
        }
        return $data;
    }

    /*-----------------------------------------------------------------------
    | GET PLANS (DB-DRIVEN) + CURRENT SUBSCRIPTION
    | GET /api/plans
    |-----------------------------------------------------------------------*/
    public function plans(): void
    {
        $this->require_method('GET');

        $plans = $this->Subscription_model->get_active_plans();
        $userId = $this->optional_token_user_id();
        $subscription = $userId > 0 ? $this->Subscription_model->get_user_subscription($userId) : null;
        $cfg = $this->razorpay_config();

        $this->send_response(true, 'Subscription plans fetched successfully.', [
            'plans'        => $plans,
            'subscription' => $subscription,
            'currency'     => $cfg['currency'],
            'test_mode'    => $cfg['test_mode'],
        ]);
    }

    /*-----------------------------------------------------------------------
    | GET MY SUBSCRIPTION & HISTORY
    | GET /api/my-subscription
    |-----------------------------------------------------------------------*/
    public function my_subscription(): void
    {
        $this->require_method('GET');
        $userId = $this->require_token_user_id(false);

        $subscription = $this->Subscription_model->get_user_subscription($userId);
        $plans = $this->Subscription_model->get_active_plans();
        $history = $this->Subscription_model->get_user_payment_history($userId);

        $this->send_response(true, 'Subscription details fetched successfully.', [
            'subscription' => $subscription,
            'plans'        => $plans,
            'history'      => $history,
        ]);
    }

    /*-----------------------------------------------------------------------
    | CREATE RAZORPAY ORDER FOR SUBSCRIPTION
    | POST /api/create-subscription-order
    | Body: { "plan_id": 2 }
    |-----------------------------------------------------------------------*/
    public function create_subscription_order(): void
    {
        $this->require_method('POST');
        $userId = $this->require_token_user_id(false);

        $planId = (int) $this->input_value('plan_id');
        if ($planId <= 0) {
            $this->send_response(false, 'Valid plan_id is required.', null, 400);
        }

        $plan = $this->Subscription_model->get_plan_by_id($planId);
        if (empty($plan)) {
            $this->send_response(false, 'Selected plan not found or inactive.', null, 404);
        }

        if (!empty($plan['is_free']) || (float) $plan['price'] <= 0) {
            $this->send_response(false, 'Free trial plan is automatically activated from your signup date.', null, 400);
        }

        $cfg = $this->razorpay_config();
        $chargeAmount = $cfg['test_mode'] ? max(1.0, (float) $cfg['test_amount']) : (float) $plan['price'];
        $amountPaise = (int) round($chargeAmount * 100);

        $receipt = 'bb_sub_' . $userId . '_' . time();
        $orderRes = $this->razorpay_api_request('POST', 'orders', [
            'amount'          => $amountPaise,
            'currency'        => $cfg['currency'],
            'receipt'         => $receipt,
            'payment_capture' => 1,
            'notes'           => [
                'user_id'   => (string) $userId,
                'plan_id'   => (string) $plan['id'],
                'plan_slug' => $plan['slug'],
                'plan_name' => $plan['name'],
            ],
        ]);

        if (!$orderRes['ok'] || empty($orderRes['data']['id'])) {
            $this->send_response(
                false,
                'Could not initiate Razorpay order: ' . ($orderRes['error'] ?? 'Unknown error'),
                null,
                502
            );
        }

        $order = $orderRes['data'];
        $orderId = (string) $order['id'];

        $paymentRecordId = $this->Subscription_model->create_payment_order_record(
            $userId,
            $plan,
            $orderId,
            $chargeAmount,
            $amountPaise,
            $cfg['currency'],
            ['receipt' => $receipt, 'test_mode' => $cfg['test_mode']]
        );

        $user = $this->db->select('name, business_name, email, mobile')->where('id', $userId)->get('users')->row_array();
        $checkoutToken = $this->make_checkout_token($orderId, $userId);
        $checkoutUrl = base_url('api/razorpay-checkout?token=' . urlencode($checkoutToken));

        $this->send_response(true, 'Razorpay order created successfully.', [
            'order_id'          => $orderId,
            'payment_record_id' => $paymentRecordId,
            'key_id'            => $cfg['key_id'],
            'amount'            => $chargeAmount,
            'amount_paise'      => $amountPaise,
            'currency'          => $cfg['currency'],
            'company_name'      => $cfg['company_name'],
            'logo_url'          => $cfg['logo_url'],
            'theme_color'       => $cfg['theme_color'],
            'checkout_url'      => $checkoutUrl,
            'plan'              => $plan,
            'prefill'           => [
                'name'    => $user['business_name'] ?: ($user['name'] ?? ''),
                'email'   => $user['email'] ?? '',
                'contact' => $user['mobile'] ?? '',
            ],
        ], 201);
    }

    /*-----------------------------------------------------------------------
    | HOSTED RAZORPAY CHECKOUT PAGE (FOR MOBILE BROWSER REDIRECT)
    | GET /api/razorpay-checkout?token=...
    |-----------------------------------------------------------------------*/
    public function razorpay_checkout(): void
    {
        header('Content-Type: text/html; charset=UTF-8');

        $token = trim((string) $this->input->get('token'));
        $parsed = $this->verify_checkout_token($token);
        if (empty($parsed)) {
            $this->render_razorpay_result_page(false, 'Invalid or Expired Checkout Link', 'Please return to billbook24 and start the payment again.');
            return;
        }

        $orderId = (string) $parsed['order_id'];
        $userId = (int) $parsed['user_id'];

        $payment = $this->Subscription_model->get_payment_by_order_id($orderId);
        if (empty($payment) || (int) $payment['user_id'] !== $userId) {
            $this->render_razorpay_result_page(false, 'Order Not Found', 'This payment order could not be found.');
            return;
        }

        if ($payment['status'] === 'paid') {
            $this->render_razorpay_result_page(true, 'Plan Already Activated', 'Your subscription payment is already confirmed. You may return to billbook24.');
            return;
        }

        $plan = $this->Subscription_model->get_plan_by_id((int) $payment['plan_id']);
        $user = $this->db->select('name, business_name, email, mobile')->where('id', $userId)->get('users')->row_array();
        $cfg = $this->razorpay_config();

        $callbackUrl = base_url('api/razorpay-callback');
        $prefillName = $user['business_name'] ?: ($user['name'] ?? 'Customer');
        $prefillEmail = $user['email'] ?? '';
        $prefillContact = preg_replace('/\D+/', '', (string) ($user['mobile'] ?? ''));
        if (strlen($prefillContact) === 10) {
            $prefillContact = '+91' . $prefillContact;
        }

        $planLabel = ($plan['name'] ?? 'Subscription') . ' (' . ($plan['duration_label'] ?? '') . ')';
        $amountRupees = number_format((float) $payment['amount'], 2);
?>
        <!DOCTYPE html>
        <html lang="en">

        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title><?= htmlspecialchars($cfg['company_name']) ?> - Subscription Checkout</title>
            <script src="https://checkout.razorpay.com/v1/checkout.js"></script>
            <style>
                * {
                    box-sizing: border-box;
                }

                body {
                    margin: 0;
                    font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
                    background: #f4f6fb;
                    color: #0b2e59;
                    display: flex;
                    min-height: 100vh;
                    align-items: center;
                    justify-content: center;
                    padding: 18px;
                }

                .card {
                    width: 100%;
                    max-width: 360px;
                    background: #fff;
                    border-radius: 24px;
                    padding: 28px 22px;
                    box-shadow: 0 16px 40px rgba(11, 46, 89, 0.09);
                    text-align: center;
                    border: 1px solid #e8ecf2;
                }

                .spinner {
                    width: 48px;
                    height: 48px;
                    border-radius: 50%;
                    border: 3.5px solid #e2e8f0;
                    border-top-color: #f28c1e;
                    animation: spin 0.85s linear infinite;
                    margin: 0 auto 14px;
                }

                @keyframes spin {
                    to {
                        transform: rotate(360deg);
                    }
                }

                .badge {
                    display: inline-block;
                    background: #eff6ff;
                    color: <?= htmlspecialchars($cfg['theme_color']) ?>;
                    font-weight: 800;
                    font-size: 10.5px; 
                    letter-spacing: 0.6px;
                    padding: 5px 12px;
                    border-radius: 999px;
                    margin-bottom: 12px;
                }

                h1 {
                    margin: 0 0 6px;
                    font-size: 19px;
                    font-weight: 800;
                    color: #0b2e59;
                }

                p {
                    margin: 0 0 14px;
                    color: #64748b;
                    font-size: 13px;
                    line-height: 1.5;
                }

                .amount {
                    font-size: 32px;
                    font-weight: 800;
                    color: #0b2e59;
                    margin: 6px 0 18px;
                }

                .btn {
                    width: 100%;
                    border: none;
                    border-radius: 14px;
                    padding: 14px 18px;
                    font-size: 15px;
                    font-weight: 700;
                    color: #fff;
                    background: linear-gradient(135deg, #0b2e59, #134a85);
                    cursor: pointer;
                }

                .cancelBtn {
                    margin-top: 10px;
                    width: 100%;
                    border: 1px solid #e2e8f0;
                    border-radius: 12px;
                    padding: 11px 16px;
                    font-size: 13px;
                    font-weight: 600;
                    color: #64748b;
                    background: #fff;
                    cursor: pointer;
                }

                .note {
                    margin-top: 14px;
                    font-size: 12px;
                    color: #64748b;
                }
            </style>
        </head>

        <body>
            <div class="card">
                <div class="spinner"></div>
                <div class="badge"><?= htmlspecialchars($cfg['company_name']) ?> · RAZORPAY</div>
                <h1><?= htmlspecialchars($planLabel) ?></h1>
                <p>Launching Razorpay payment sheet for UPI, Cards &amp; NetBanking.</p>
                <div class="amount">₹<?= htmlspecialchars($amountRupees) ?></div>
                <button id="payBtn" class="btn" onclick="openCheckout()">Open Payment Sheet</button>
                <button id="cancelBtn" class="cancelBtn" onclick="notifyRN({type:'payment_cancelled'})">Cancel Payment</button>
                <p id="statusMsg" class="note">Connecting to Razorpay...</p>
            </div>

            <form id="verifyForm" method="POST" action="<?= htmlspecialchars($callbackUrl) ?>" style="display:none;">
                <input type="hidden" name="razorpay_payment_id" id="rzp_payment_id" />
                <input type="hidden" name="razorpay_order_id" id="rzp_order_id" />
                <input type="hidden" name="razorpay_signature" id="rzp_signature" />
                <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>" />
            </form>

            <script>
                function notifyRN(obj) {
                    try {
                        if (window.ReactNativeWebView && window.ReactNativeWebView.postMessage) {
                            window.ReactNativeWebView.postMessage(JSON.stringify(obj));
                            return true;
                        }
                    } catch (e) {}
                    return false;
                }

                var options = {
                    key: <?= json_encode($cfg['key_id']) ?>,
                    amount: <?= (int) $payment['amount_paise'] ?>,
                    currency: <?= json_encode($payment['currency']) ?>,
                    name: <?= json_encode($cfg['company_name']) ?>,
                    description: <?= json_encode($planLabel) ?>,
                    image: <?= json_encode($cfg['logo_url']) ?>,
                    order_id: <?= json_encode($orderId) ?>,
                    prefill: {
                        name: <?= json_encode($prefillName) ?>,
                        email: <?= json_encode($prefillEmail) ?>,
                        contact: <?= json_encode($prefillContact) ?>
                    },
                    theme: {
                        color: <?= json_encode($cfg['theme_color']) ?>
                    },
                    handler: function(response) {
                        document.getElementById('statusMsg').innerText = 'Verifying payment, please wait...';
                        var sent = notifyRN({
                            type: 'payment_success',
                            razorpay_payment_id: response.razorpay_payment_id,
                            razorpay_order_id: response.razorpay_order_id,
                            razorpay_signature: response.razorpay_signature
                        });
                        if (!sent) {
                            document.getElementById('rzp_payment_id').value = response.razorpay_payment_id;
                            document.getElementById('rzp_order_id').value = response.razorpay_order_id;
                            document.getElementById('rzp_signature').value = response.razorpay_signature;
                            document.getElementById('verifyForm').submit();
                        }
                    },
                    modal: {
                        ondismiss: function() {
                            document.getElementById('statusMsg').innerText = 'Payment cancelled. Tap Pay to retry.';
                            notifyRN({
                                type: 'payment_cancelled'
                            });
                        }
                    }
                };

                function openCheckout() {
                    if (typeof Razorpay === 'undefined') {
                        document.getElementById('statusMsg').innerText = 'Unable to load Razorpay. Check your internet connection and tap Pay.';
                        return;
                    }
                    var rzp = new Razorpay(options);
                    rzp.on('payment.failed', function(resp) {
                        var msg = (resp && resp.error && resp.error.description) ? resp.error.description : 'Payment failed.';
                        document.getElementById('statusMsg').innerText = msg;
                        notifyRN({
                            type: 'payment_failed',
                            description: msg,
                            code: resp && resp.error ? resp.error.code : '',
                            reason: resp && resp.error ? resp.error.reason : ''
                        });
                    });
                    rzp.open();
                }

                window.addEventListener('load', function() {
                    setTimeout(openCheckout, 200);
                });
            </script>
        </body>

        </html>
    <?php
        exit;
    }

    /*-----------------------------------------------------------------------
    | RAZORPAY CHECKOUT CALLBACK (BROWSER POST)
    | POST /api/razorpay-callback
    |-----------------------------------------------------------------------*/
    public function razorpay_callback(): void
    {
        header('Content-Type: text/html; charset=UTF-8');

        $orderId   = trim((string) ($this->input->post('razorpay_order_id') ?: $this->input->get('razorpay_order_id')));
        $paymentId = trim((string) ($this->input->post('razorpay_payment_id') ?: $this->input->get('razorpay_payment_id')));
        $signature = trim((string) ($this->input->post('razorpay_signature') ?: $this->input->get('razorpay_signature')));

        if ($orderId === '' || $paymentId === '' || $signature === '') {
            $this->render_razorpay_result_page(false, 'Incomplete Payment Details', 'Required Razorpay parameters were missing. Please verify in the app.');
            return;
        }

        $cfg = $this->razorpay_config();
        $expectedSig = hash_hmac('sha256', $orderId . '|' . $paymentId, $cfg['key_secret']);

        if (!hash_equals($expectedSig, $signature)) {
            $this->render_razorpay_result_page(false, 'Payment Verification Failed', 'Invalid payment signature detected.');
            return;
        }

        try {
            $sub = $this->Subscription_model->activate_subscription_from_payment($orderId, $paymentId, $signature, [
                'verified_via' => 'browser_callback',
            ]);
            $msg = 'Your "' . ($sub['plan_name'] ?? 'Subscription') . '" is now active until ' . ($sub['end_date'] ?? '') . '. Please return to the billbook24 app.';
            $this->render_razorpay_result_page(true, 'Payment Successful!', $msg);
        } catch (Exception $e) {
            $this->render_razorpay_result_page(false, 'Activation Error', $e->getMessage());
        }
    }

    private function render_razorpay_result_page(bool $success, string $title, string $message): void
    {
        $accent = $success ? '#16a34a' : '#e5484d';
        $icon = $success ? '✓' : '!';
    ?>
        <!DOCTYPE html>
        <html lang="en">

        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title><?= htmlspecialchars($title) ?></title>
            <style>
                body {
                    margin: 0;
                    font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
                    background: #f4f6fb;
                    color: #0b2e59;
                    display: flex;
                    min-height: 100vh;
                    align-items: center;
                    justify-content: center;
                    padding: 20px;
                }

                .card {
                    width: 100%;
                    max-width: 420px;
                    background: #fff;
                    border-radius: 22px;
                    padding: 32px 24px;
                    box-shadow: 0 16px 40px rgba(11, 46, 89, 0.10);
                    text-align: center;
                }

                .circle {
                    width: 64px;
                    height: 64px;
                    border-radius: 32px;
                    background: <?= $accent ?>;
                    color: #fff;
                    font-size: 32px;
                    font-weight: 800;
                    line-height: 64px;
                    margin: 0 auto 16px;
                }

                h1 {
                    margin: 0 0 8px;
                    font-size: 22px;
                }

                p {
                    margin: 0 0 22px;
                    color: #475569;
                    font-size: 14.5px;
                    line-height: 1.55;
                }

                .btn {
                    display: inline-block;
                    background: #0b2e59;
                    color: #fff;
                    text-decoration: none;
                    padding: 13px 26px;
                    border-radius: 12px;
                    font-weight: 700;
                    font-size: 14px;
                    border: none;
                    cursor: pointer;
                }
            </style>
        </head>

        <body>
            <div class="card">
                <div class="circle"><?= $icon ?></div>
                <h1><?= htmlspecialchars($title) ?></h1>
                <p><?= htmlspecialchars($message) ?></p>
                <button class="btn" onclick="try{window.location.href='billbook24://payment-success';}catch(e){} setTimeout(function(){window.close();},300);">Return to billbook24</button>
            </div>
            <script>
                try {
                    if (window.ReactNativeWebView && window.ReactNativeWebView.postMessage) {
                        window.ReactNativeWebView.postMessage(JSON.stringify({
                            type: 'payment_callback_result',
                            success: <?= $success ? 'true' : 'false' ?>,
                            title: <?= json_encode($title) ?>,
                            message: <?= json_encode($message) ?>
                        }));
                    }
                } catch (e) {}
            </script>
        </body>

        </html>
<?php
        exit;
    }

    /*-----------------------------------------------------------------------
    | VERIFY SUBSCRIPTION PAYMENT (MOBILE APP POLL OR DIRECT VERIFY)
    | POST /api/verify-subscription-payment
    | Body: { "order_id", "razorpay_payment_id"?, "razorpay_signature"? }
    |-----------------------------------------------------------------------*/
    public function verify_subscription_payment(): void
    {
        $this->require_method('POST');
        $userId = $this->require_token_user_id(false);

        $orderId   = trim((string) $this->input_value('order_id', $this->input_value('razorpay_order_id')));
        $paymentId = trim((string) $this->input_value('razorpay_payment_id'));
        $signature = trim((string) $this->input_value('razorpay_signature'));

        if ($orderId === '') {
            $this->send_response(false, 'order_id is required.', null, 400);
        }

        $payment = $this->Subscription_model->get_payment_by_order_id($orderId);
        if (empty($payment) || (int) $payment['user_id'] !== $userId) {
            $this->send_response(false, 'Payment order not found for your account.', null, 404);
        }

        // Already paid (e.g., activated by browser callback)
        if ($payment['status'] === 'paid') {
            $subscription = $this->Subscription_model->get_user_subscription($userId);
            $this->send_response(true, 'Subscription is active.', [
                'verified'       => true,
                'payment_status' => 'paid',
                'subscription'   => $subscription,
            ]);
        }

        // Case 1: Signature sent directly from client
        if ($paymentId !== '' && $signature !== '') {
            $cfg = $this->razorpay_config();
            $expected = hash_hmac('sha256', $orderId . '|' . $paymentId, $cfg['key_secret']);
            if (!hash_equals($expected, $signature)) {
                $this->send_response(false, 'Invalid payment signature.', [
                    'verified'       => false,
                    'payment_status' => 'failed',
                ], 400);
            }

            $subscription = $this->Subscription_model->activate_subscription_from_payment($orderId, $paymentId, $signature, [
                'verified_via' => 'api_signature',
            ]);

            $this->send_response(true, 'Payment verified and subscription activated.', [
                'verified'       => true,
                'payment_status' => 'paid',
                'subscription'   => $subscription,
            ]);
        }

        // Case 2: Query Razorpay Order Payments API directly
        $rzpRes = $this->razorpay_api_request('GET', 'orders/' . urlencode($orderId) . '/payments');
        if ($rzpRes['ok'] && !empty($rzpRes['data']['items']) && is_array($rzpRes['data']['items'])) {
            foreach ($rzpRes['data']['items'] as $item) {
                $st = strtolower((string) ($item['status'] ?? ''));
                if (in_array($st, ['captured', 'authorized'], true) && !empty($item['id'])) {
                    $subscription = $this->Subscription_model->activate_subscription_from_payment(
                        $orderId,
                        (string) $item['id'],
                        '',
                        ['verified_via' => 'razorpay_orders_api', 'rzp_status' => $st]
                    );

                    $this->send_response(true, 'Payment confirmed and subscription activated.', [
                        'verified'       => true,
                        'payment_status' => 'paid',
                        'subscription'   => $subscription,
                    ]);
                }
            }
        }

        $subscription = $this->Subscription_model->get_user_subscription($userId);
        $this->send_response(true, 'Payment is not completed yet.', [
            'verified'       => false,
            'payment_status' => $payment['status'],
            'subscription'   => $subscription,
        ]);
    }

    /*-----------------------------------------------------------------------
    | DELETE ACCOUNT (PERMANENTLY REMOVES USER AND ALL BUSINESS DATA)
    | POST|DELETE /api/delete-account
    | Body: { "confirm_text": "DELETE" }
    |-----------------------------------------------------------------------*/
    public function delete_account(): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? '');
        if ($method === 'OPTIONS') {
            $this->send_response(true, 'OK', null, 200);
        }
        if (!in_array($method, ['POST', 'DELETE'], true)) {
            $this->send_response(false, 'Method not allowed. Please use POST or DELETE.', null, 405);
        }

        $decoded = $this->validate_token(true);
        $userId = $this->require_token_user_id(false);

        $confirmText = trim((string) $this->input_value('confirm_text', $this->input_value('confirmation')));
        if (strtoupper($confirmText) !== 'DELETE') {
            $this->send_response(false, 'Please type DELETE to confirm permanent account deletion.', null, 400);
        }

        $user = $this->db->get_where('users', ['id' => $userId])->row_array();
        if (empty($user)) {
            $this->send_response(false, 'User account not found.', null, 404);
        }

        $saleRows = $this->db->select('id')->where('admin_id', $userId)->get('sales')->result_array();
        $saleIds = array_map('intval', array_column($saleRows, 'id'));
        $invSettings = $this->db->select('signature_image')->where('admin_id', $userId)->get('invoice_settings')->row_array();

        $this->db->trans_begin();

        try {
            if (!empty($saleIds)) {
                $this->db->where_in('sale_id', $saleIds)->delete('sale_items');
            }
            $this->db->where('admin_id', $userId)->delete('sales');
            $this->db->where('admin_id', $userId)->delete('stock_purchases');
            $this->db->where('admin_id', $userId)->delete('product');
            $this->db->where('admin_id', $userId)->delete('category');
            $this->db->where('admin_id', $userId)->delete('customers');
            $this->db->where('admin_id', $userId)->delete('invoice_settings');
            $this->db->where('admin_id', $userId)->delete('invoice_templates');

            if ($this->db->table_exists('user_subscriptions')) {
                $this->db->where('user_id', $userId)->delete('user_subscriptions');
            }
            if ($this->db->table_exists('subscription_payments')) {
                $this->db->where('user_id', $userId)->delete('subscription_payments');
            }

            if (!empty($user['mobile'])) {
                $this->db->where('mobile', $user['mobile'])->delete('user_login_otps');
                $this->db->where('mobile', $user['mobile'])->delete('user_registration_otps');
            }

            $this->db->where('id', $userId)->delete('users');

            if ($this->db->trans_status() === false) {
                throw new Exception('Failed to delete account data.');
            }

            $this->db->trans_commit();
        } catch (Exception $e) {
            $this->db->trans_rollback();
            $this->send_response(false, $e->getMessage(), null, 500);
        }

        // Cleanup uploaded invoice files & signature
        foreach ($saleIds as $sid) {
            @unlink(FCPATH . 'uploads/invoices/invoice-' . $sid . '.pdf');
            @unlink(FCPATH . 'uploads/invoices/invoice-' . $sid . '.jpg');
        }
        if (!empty($invSettings['signature_image'])) {
            @unlink(FCPATH . 'uploads/signatures/' . $invSettings['signature_image']);
        }

        // Blacklist current token and clear cookie
        if ($this->db->table_exists('token_blacklist') && !empty($decoded->token)) {
            @$this->db->insert('token_blacklist', [
                'token'      => $decoded->token,
                'expires_at' => date('Y-m-d H:i:s', (int) ($decoded->exp ?? time())),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }
        setcookie('bb_auth_token', '', ['expires' => time() - 3600, 'path' => '/']);

        $this->send_response(true, 'Your account and all associated data have been permanently deleted.', [
            'deleted_user_id' => $userId,
        ]);
    }

    /*-----------------------------------------------------------------------
    | PUBLIC LEGAL DOCUMENTS (PRIVACY POLICY & TERMS AND CONDITIONS)
    | GET /api/privacy-policy
    | GET /api/terms-and-conditions
    | GET /api/legal-page?type=privacy-policy|terms-and-conditions
    |-----------------------------------------------------------------------*/
    private function build_privacy_policy_data(): array
    {
        return [
            'app_name'     => 'billbook24',
            'title'        => 'Privacy Policy',
            'subtitle'     => 'How billbook24 collects, uses & protects your business data',
            'version'      => '1.0',
            'last_updated' => '11 December 2026',
            'company_name' => 'Vision Technolabs',
            'summary'      => 'Your invoices, inventory, and customer records belong strictly to your business. Razorpay handles subscription payments securely without storing your card or UPI PIN on billbook24 servers, and you can permanently delete your account anytime.',
            'content'      => '
        <h2>1. Overview & Data Controller</h2>
        <p>Welcome to billbook24, operated by Vision Technolabs (Naroda, Ahmedabad, Gujarat, India). We respect your privacy and are committed to safeguarding the business, customer, and personal information you entrust to us while using our mobile application and web services.</p>

        <h2>2. Information We Collect</h2>
        <p>To deliver GST and non-GST invoicing, inventory tracking, customer ledger management, and subscription billing, billbook24 collects only the data necessary to run your account.</p>
        <ul>
            <li>Account &amp; Business Details: Name, mobile number, email address, business name, GSTIN, business address, bank details, and authorized signature image.</li>
            <li>Billing &amp; Inventory Records: Products, categories, barcodes, stock quantities, customer/party contact details, and sales invoices you generate.</li>
            <li>Device Permissions (On-Demand): Camera access for scanning product barcodes and Photo Library access for uploading business logos, product images, or signatures.</li>
        </ul>

        <h2>3. How We Use Your Information</h2>
        <p>Your information is used strictly to operate and improve billbook24 features for your business.</p>
        <ul>
            <li>Authenticate your account securely via OTP verification.</li>
            <li>Create customizable invoices, downloadable PDF bills, tax breakdowns, and product barcodes.</li>
            <li>Send invoices and payment reminders to your customers via WhatsApp when initiated by you.</li>
            <li>Manage your 30-day Free Trial and active subscription plans.</li>
            <li>Provide timely customer and technical support.</li>
        </ul>

        <h2>4. Payments &amp; Third-Party Services</h2>
        <p>Subscription upgrades are processed securely through Razorpay in INR. billbook24 never collects, views, or stores your UPI PIN, credit/debit card numbers, or net-banking credentials. We store only order references, payment IDs, plan duration, and payment verification status.</p>
        <p>We never sell, rent, or trade your customer lists, product pricing, or sales records to any third party.</p>

        <h2>5. Data Storage &amp; Security</h2>
        <p>All API communications are transmitted over encrypted HTTPS/TLS with JWT authentication and strict per-business data isolation using Asia/Kolkata audit timestamps.</p>

        <h2>6. Your Rights &amp; Permanent Account Deletion</h2>
        <p>You retain full ownership of your business data. You may update your Business Profile or permanently delete your account at any time directly inside the app via More -&gt; Delete account (typing DELETE removes your profile, invoices, products, customers, and uploaded files).</p>

        <h2>7. Policy Updates</h2>
        <p>We may update this Privacy Policy from time to time as new billbook24 features are released. Continued use of the app after updates constitutes acceptance of the revised policy.</p>

        <h2>8. Contact Us</h2>
        <p>If you have any questions or requests regarding your privacy or data, please reach out to Vision Technolabs using the contact details below.</p>
        ',
            'contact'      => [
                'email'   => 'contact@visiontechnolabs.com',
                'phone'   => '+91 8128966157',
                'website' => 'https://visiontechnolabs.com',
            ],
        ];
    }

    private function build_terms_conditions_data(): array
    {
        return [
            'app_name'     => 'billbook24',
            'title'        => 'Terms & Conditions',
            'subtitle'     => 'Rules, subscription terms & responsibilities for using billbook24',
            'version'      => '1.0',
            'last_updated' => '11 December 2026',
            'company_name' => 'Vision Technolabs',
            'summary'      => 'Includes a 30-day Free Trial counted from account creation, INR subscription plans via Razorpay, full ownership of your business records, and standard acceptable-use terms governed under Indian law.',
            'content'      => '
        <h2>1. Acceptance of Terms</h2>
        <p>By downloading, registering on, or using the billbook24 application (operated by Vision Technolabs), you agree to comply with these Terms and Conditions. If you do not agree with these terms, please discontinue using the application.</p>

        <h2>2. Application Purpose</h2>
        <p>billbook24 is a mobile billing, invoicing, inventory, and customer management platform designed to help businesses generate GST/non-GST bills, scan barcodes, track stock, and share invoices cleanly with customers.</p>

        <h2>3. User Accounts &amp; OTP Verification</h2>
        <p>To access billing features, you must register with a valid mobile number and email address verified via OTP. You are responsible for safeguarding your device, login session, and all billing activities performed under your account.</p>

        <h2>4. Free Trial, Subscriptions &amp; Plan Expiry</h2>
        <p>Every new registered account receives an automatic 30-day Free Trial calculated from the account creation date. Upon expiration of your Free Trial or paid plan (1 Month, 6 Months, or 12 Months), operational features are restricted until an active plan is purchased via Razorpay.</p>
        <p>Paid subscription charges are billed in INR, activated immediately upon successful payment verification, and are non-transferable.</p>

        <h2>5. Invoices, Tax &amp; Customer Data</h2>
        <p>You retain complete ownership of all invoices, product catalogs, stock records, and customer lists entered in billbook24. You are solely responsible for the accuracy of GSTIN, tax rates, discounts, invoice totals, and lawful WhatsApp communication with your customers.</p>

        <h2>6. Acceptable Use</h2>
        <p>You agree not to misuse billbook24, attempt unauthorized API access, bypass subscription restrictions, reverse engineer the platform, or generate fraudulent or unlawful invoices.</p>

        <h2>7. Account Suspension &amp; Deletion</h2>
        <p>We reserve the right to suspend accounts that violate these Terms or abuse the platform. You may also permanently delete your account and all associated business records anytime via More -&gt; Delete account.</p>

        <h2>8. Limitation of Liability</h2>
        <p>billbook24 is provided on an "as-is" and "as-available" basis. To the maximum extent permitted by law, Vision Technolabs is not liable for indirect business losses, tax filing penalties, or third-party payment gateway or WhatsApp service interruptions.</p>

        <h2>9. Governing Law &amp; Changes</h2>
        <p>These Terms are governed by the laws of India with jurisdiction in Ahmedabad, Gujarat. We may revise these Terms periodically, and continued use of billbook24 indicates acceptance of the updated terms.</p>

        <h2>10. Contact Us</h2>
        <p>If you have any questions regarding these Terms and Conditions, please contact Vision Technolabs using the details below.</p>
        ',
            'contact'      => [
                'email'   => 'contact@visiontechnolabs.com',
                'phone'   => '+91 8128966157',
                'website' => 'https://visiontechnolabs.com',
            ],
        ];
    }

    public function privacy_policy(): void
    {
        $this->require_method('GET');
        $this->send_response(true, 'Privacy Policy fetched successfully.', $this->build_privacy_policy_data());
    }

    public function terms_and_conditions(): void
    {
        $this->require_method('GET');
        $this->send_response(true, 'Terms & Conditions fetched successfully.', $this->build_terms_conditions_data());
    }

    public function legal_page(): void
    {
        $this->require_method('GET');
        $type = strtolower(trim((string) $this->input_value('type', $this->input_value('slug'))));
        if ($type === '') {
            $this->send_response(false, 'type or slug parameter is required.', null, 400);
        }

        if (in_array($type, ['privacy', 'privacy-policy', 'privacy_policy'], true)) {
            $this->send_response(true, 'Privacy Policy fetched successfully.', $this->build_privacy_policy_data());
        }
        if (in_array($type, ['terms', 'terms-and-conditions', 'terms_and_conditions', 'terms-conditions', 'tnc'], true)) {
            $this->send_response(true, 'Terms & Conditions fetched successfully.', $this->build_terms_conditions_data());
        }

        $this->send_response(false, 'Requested legal document was not found.', null, 404);
    }
}
