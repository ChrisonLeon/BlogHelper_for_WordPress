<?php
/**
 * Plugin Name: Blog Helper
 * Plugin URI: https://chrison.cn/work/433.html
 * Description: 一款可以一键同步微信运动步数、快速发布心情状态等功能的插件。
 * Version: 1.0.0
 * Author: Chrison
 * Author URI: https://chrison.cn
 * License: GPL v2 or later
 * Text Domain: blog-helper
 */

// 防止直接访问
if (!defined('ABSPATH')) {
    exit;
}

/**
 * 使用 Cravatar 替代 Gravatar（国内加速）
 */
function blog_helper_use_cravatar($url) {
    $gravatar_domains = array(
        'secure.gravatar.com',
        'www.gravatar.com',
        'gravatar.com',
        '0.gravatar.com',
        '1.gravatar.com',
        '2.gravatar.com',
        '3.gravatar.com'
    );
    
    foreach ($gravatar_domains as $domain) {
        if (strpos($url, $domain) !== false) {
            $url = str_replace($domain, 'cn.cravatar.com', $url);
            $url = str_replace('http://', 'https://', $url);
            break;
        }
    }
    
    return $url;
}
add_filter('get_avatar_url', 'blog_helper_use_cravatar', 10, 1);
add_filter('get_avatar', 'blog_helper_use_cravatar', 10, 1);

// 定义插件常量
define('BLOG_HELPER_VERSION', '1.4.0');
define('BLOG_HELPER_PLUGIN_URL', plugin_dir_url(__FILE__));
define('BLOG_HELPER_PLUGIN_DIR', plugin_dir_path(__FILE__));

/**
 * 插件激活时的操作
 */
function blog_helper_activate() {
    // 创建数据库表
    blog_helper_create_tables();
    
    // 设置默认选项
    $default_options = array(
        'secret_key' => wp_generate_password(32, false),
        'mid' => '0',
        'showMyStatus' => '1',
        'showTime' => '6',
        'icon_color' => 'white', // 新增：图标颜色，默认白色
        'frontFormat' => blog_helper_default_params_code(),
        'customCSS' => blog_helper_default_css_code()
    );
    
    add_option('blog_helper_options', $default_options);
    
    // 添加API路由 - 使用更通用的规则
    add_rewrite_rule('^api/chrison/blog_help/?$', 'index.php?blog_helper_api=1', 'top');
    
    // 刷新重写规则
    flush_rewrite_rules();
}
register_activation_hook(__FILE__, 'blog_helper_activate');

/**
 * 插件禁用时的操作
 */
function blog_helper_deactivate() {
    flush_rewrite_rules();
}
register_deactivation_hook(__FILE__, 'blog_helper_deactivate');

/**
 * 创建数据库表
 */
function blog_helper_create_tables() {
    global $wpdb;
    
    $charset_collate = $wpdb->get_charset_collate();
    $table_wechat = $wpdb->prefix . 'blog_helper_wechat';
    $table_status = $wpdb->prefix . 'blog_helper_status';
    
    $sql_wechat = "CREATE TABLE IF NOT EXISTS {$table_wechat} (
        id int(10) unsigned NOT NULL AUTO_INCREMENT,
        openid varchar(32) NOT NULL,
        steps int(32) NOT NULL,
        created datetime NOT NULL,
        PRIMARY KEY (id),
        KEY created (created)
    ) {$charset_collate};";
    
    $sql_status = "CREATE TABLE IF NOT EXISTS {$table_status} (
        id int(10) unsigned NOT NULL AUTO_INCREMENT,
        openid varchar(32) NOT NULL,
        emojiId varchar(32) NOT NULL,
        emojiName varchar(32) NOT NULL,
        customText varchar(32) NOT NULL,
        created datetime NOT NULL,
        PRIMARY KEY (id),
        KEY created (created)
    ) {$charset_collate};";
    
    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql_wechat);
    dbDelta($sql_status);
}

/**
 * 添加查询变量
 */
function blog_helper_query_vars($vars) {
    $vars[] = 'blog_helper_api';
    return $vars;
}
add_filter('query_vars', 'blog_helper_query_vars');

/**
 * 处理API请求 - 改进版本
 */
function blog_helper_parse_request($wp) {
    // 检查是否匹配API路由
    if (isset($wp->query_vars['blog_helper_api']) && $wp->query_vars['blog_helper_api'] == 1) {
        blog_helper_handle_api_request();
        exit;
    }
    
    // 备用方案：直接检查请求URI
    $request_uri = $_SERVER['REQUEST_URI'];
    if (strpos($request_uri, '/api/chrison/blog_help') !== false) {
        blog_helper_handle_api_request();
        exit;
    }
}
add_action('parse_request', 'blog_helper_parse_request');

/**
 * 处理API请求的核心函数
 */
function blog_helper_handle_api_request() {
    // 设置响应头
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    
    // 处理OPTIONS请求（CORS预检）
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(200);
        exit;
    }
    
    // 检查请求方法
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        blog_helper_send_json_error('只支持POST请求', 405);
        return;
    }
    
    // 获取输入数据
    $input_data = blog_helper_get_json_input();
    
    if ($input_data === null) {
        return;
    }
    
    $action = isset($input_data['action']) ? $input_data['action'] : '';
    
    if (empty($action)) {
        blog_helper_send_json_error('缺少action参数', 400);
        return;
    }
    
    // 根据action处理请求
    switch ($action) {
        case 'steps':
            blog_helper_handle_steps($input_data);
            break;
        case 'status':
            blog_helper_handle_status($input_data);
            break;
        case 'storys':
            blog_helper_handle_storys($input_data);
            break;
        default:
            blog_helper_send_json_error('无效的action参数: ' . $action, 400);
            break;
    }
}

/**
 * 获取JSON输入
 */
function blog_helper_get_json_input() {
    $input = file_get_contents('php://input');
    
    if (empty($input)) {
        blog_helper_send_json_error('请求体为空', 400);
        return null;
    }
    
    $data = json_decode($input, true);
    
    if (json_last_error() !== JSON_ERROR_NONE) {
        blog_helper_send_json_error('无效的JSON数据：' . json_last_error_msg(), 400);
        return null;
    }
    
    return $data ?: array();
}

/**
 * 处理微信运动步数同步
 */
function blog_helper_handle_steps($input_data) {
    date_default_timezone_set('PRC');
    $action = isset($input_data['action']) ? $input_data['action'] : '';
    $openid = isset($input_data['openid']) ? $input_data['openid'] : '';
    $steps = isset($input_data['steps']) ? $input_data['steps'] : '';
    $timestamp = isset($input_data['timestamp']) ? $input_data['timestamp'] : '';
    $sign = isset($input_data['sign']) ? $input_data['sign'] : '';
    
    // 参数验证
    if (empty($openid)) {
        blog_helper_send_json_error('缺少openid参数', 400);
        return;
    }
    
    if (empty($steps)) {
        blog_helper_send_json_error('缺少steps参数', 400);
        return;
    }
    
    if (empty($sign)) {
        blog_helper_send_json_error('缺少sign参数', 400);
        return;
    }
    
    // 验证签名
    $options = get_option('blog_helper_options');
    $secret = isset($options['secret_key']) ? $options['secret_key'] : '';
    
    if (empty($secret)) {
        blog_helper_send_json_error('插件未正确配置密钥', 500);
        return;
    }
    
    $_sign = md5($action . $openid . $steps . $secret);
    
    if ($_sign !== $sign) {
        blog_helper_send_json_error('签名验证失败', 403);
        return;
    }
    
    // 保存数据
    $syncTime = date('Y-m-d H:i:s', is_numeric($timestamp) ? $timestamp : time());
    
    global $wpdb;
    $table = $wpdb->prefix . 'blog_helper_wechat';
    
    $result = $wpdb->insert(
        $table,
        array(
            'openid' => sanitize_text_field($openid),
            'steps' => intval($steps),
            'created' => $syncTime
        ),
        array('%s', '%d', '%s')
    );
    
    if ($result !== false) {
        blog_helper_send_json_success('微信运动步数同步成功');
    } else {
        blog_helper_send_json_error('数据保存失败: ' . $wpdb->last_error, 500);
    }
}

/**
 * 处理状态同步
 */
function blog_helper_handle_status($input_data) {
    date_default_timezone_set('PRC');
    $action = isset($input_data['action']) ? $input_data['action'] : '';
    $openid = isset($input_data['openid']) ? $input_data['openid'] : '';
    $emojiId = isset($input_data['emojiId']) ? $input_data['emojiId'] : '';
    $emojiName = isset($input_data['emojiName']) ? $input_data['emojiName'] : '';
    $customText = isset($input_data['customText']) ? $input_data['customText'] : '';
    $timestamp = isset($input_data['timestamp']) ? $input_data['timestamp'] : '';
    $sign = isset($input_data['sign']) ? $input_data['sign'] : '';
    
    // 参数验证
    if (empty($openid)) {
        blog_helper_send_json_error('缺少openid参数', 400);
        return;
    }
    
    if (empty($emojiId)) {
        blog_helper_send_json_error('缺少emojiId参数', 400);
        return;
    }
    
    if (empty($sign)) {
        blog_helper_send_json_error('缺少sign参数', 400);
        return;
    }
    
    // 验证签名
    $options = get_option('blog_helper_options');
    $secret = isset($options['secret_key']) ? $options['secret_key'] : '';
    
    if (empty($secret)) {
        blog_helper_send_json_error('插件未正确配置密钥', 500);
        return;
    }
    
    $_sign = md5($action . $openid . $emojiId . $secret);
    
    if ($_sign !== $sign) {
        blog_helper_send_json_error('签名验证失败', 403);
        return;
    }
    
    // 保存数据
    $syncTime = date('Y-m-d H:i:s', is_numeric($timestamp) ? $timestamp : time());
    
    global $wpdb;
    $table = $wpdb->prefix . 'blog_helper_status';
    
    $result = $wpdb->insert(
        $table,
        array(
            'openid' => sanitize_text_field($openid),
            'emojiId' => sanitize_text_field($emojiId),
            'emojiName' => sanitize_text_field($emojiName),
            'customText' => sanitize_text_field($customText),
            'created' => $syncTime
        ),
        array('%s', '%s', '%s', '%s', '%s')
    );
    
    if ($result !== false) {
        blog_helper_send_json_success('状态同步成功');
    } else {
        blog_helper_send_json_error('数据保存失败: ' . $wpdb->last_error, 500);
    }
}

/**
 * 处理文章发布
 */
function blog_helper_handle_storys($input_data) {
    date_default_timezone_set('PRC');
    $action = isset($input_data['action']) ? $input_data['action'] : '';
    $openid = isset($input_data['openid']) ? $input_data['openid'] : '';
    $title = isset($input_data['title']) ? $input_data['title'] : '';
    $content = isset($input_data['content']) ? $input_data['content'] : '';
    $tags = isset($input_data['tags']) ? $input_data['tags'] : '';
    $image = isset($input_data['image']) ? $input_data['image'] : '';
    $images = isset($input_data['images']) ? $input_data['images'] : '';
    $imagePosition = isset($input_data['imagePosition']) ? $input_data['imagePosition'] : '';
    $imageLayout = isset($input_data['imageLayout']) ? $input_data['imageLayout'] : '';
    $location = isset($input_data['location']) ? $input_data['location'] : array();
    $timestamp = isset($input_data['timestamp']) ? $input_data['timestamp'] : '';
    $sign = isset($input_data['sign']) ? $input_data['sign'] : '';
    
    // 参数验证
    if (empty($openid)) {
        blog_helper_send_json_error('缺少openid参数', 400);
        return;
    }
    
    if (empty($title)) {
        blog_helper_send_json_error('缺少title参数', 400);
        return;
    }
    
    if (empty($sign)) {
        blog_helper_send_json_error('缺少sign参数', 400);
        return;
    }
    
    // 验证签名
    $options = get_option('blog_helper_options');
    $secret = isset($options['secret_key']) ? $options['secret_key'] : '';
    $mid = isset($options['mid']) ? $options['mid'] : '';
    
    if (empty($secret)) {
        blog_helper_send_json_error('插件未正确配置密钥', 500);
        return;
    }
    
    $_sign = md5($action . $openid . $title . $secret);
    
    if ($_sign !== $sign) {
        blog_helper_send_json_error('签名验证失败', 403);
        return;
    }
    
    if (empty($mid) || $mid === '0') {
        blog_helper_send_json_error('请先在插件设置中配置分类ID', 400);
        return;
    }
    
    // 创建文章
    $slug = sanitize_title($title);
    
    global $wpdb;
    
    // 确保slug唯一
    $existing = $wpdb->get_var($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = 'post'",
        $slug
    ));
    
    if ($existing) {
        $slug .= '-' . time();
    }
    
    $post_data = array(
        'post_title' => sanitize_text_field($title),
        'post_name' => $slug,
        'post_date' => current_time('mysql'),
        'post_date_gmt' => current_time('mysql', 1),
        'post_modified' => current_time('mysql'),
        'post_modified_gmt' => current_time('mysql', 1),
        'post_content' => wp_kses_post($content),
        'post_author' => 1,
        'post_type' => 'post',
        'post_status' => 'publish',
        'comment_status' => 'open',
        'ping_status' => 'open'
    );
    
    $post_id = wp_insert_post($post_data, true);
    
    if (is_wp_error($post_id)) {
        blog_helper_send_json_error('文章创建失败: ' . $post_id->get_error_message(), 500);
        return;
    }
    
    // 设置分类
    wp_set_post_categories($post_id, array(intval($mid)));
    
    // 处理标签
    if (!empty($tags)) {
        $tag_names = is_array($tags) ? $tags : explode(',', str_replace('，', ',', $tags));
        $tag_names = array_map('sanitize_text_field', $tag_names);
        wp_set_post_tags($post_id, $tag_names);
    }
    
    // 添加来源信息
    update_post_meta($post_id, 'chrison_via', '微信小程序');
    
    // 添加定位信息
    if (!empty($location) && is_array($location)) {
        foreach ($location as $key => $value) {
            if (!empty($value)) {
                update_post_meta($post_id, 'chrison_location_' . sanitize_key($key), sanitize_text_field($value));
            }
        }
    }
    
    blog_helper_send_json_success('发布成功', array('post_id' => $post_id));
}

/**
 * 发送JSON成功响应
 */
function blog_helper_send_json_success($message, $data = array()) {
    $response = array(
        'status' => 'success',
        'message' => $message
    );
    
    if (!empty($data)) {
        $response = array_merge($response, $data);
    }
    
    wp_send_json($response, 200);
}

/**
 * 发送JSON错误响应
 */
function blog_helper_send_json_error($message, $code = 400) {
    wp_send_json(array(
        'status' => 'fail',
        'message' => $message
    ), $code);
}

// ========== 新增短代码支持 ==========

/**
 * 短代码：显示前端步数和状态信息
 * 用法：[chrison_full]
 */
function blog_helper_front_shortcode() {
    // 开始输出缓冲
    ob_start();
    blog_helper_render_front();
    return ob_get_clean();
}
add_shortcode('chrison_full', 'blog_helper_front_shortcode');

/**
 * 短代码：显示状态气泡
 * 用法：[chrison_status]
 */
function blog_helper_status_shortcode() {
    // 开始输出缓冲
    ob_start();
    blog_helper_render_status();
    return ob_get_clean();
}
add_shortcode('chrison_status', 'blog_helper_status_shortcode');

function blog_helper_render_front() {
    $options = get_option('blog_helper_options');
    $frontFormat = $options['frontFormat'];
    $customCSS = $options['customCSS'];
    $icon_color = isset($options['icon_color']) ? $options['icon_color'] : 'white'; // 获取图标颜色设置
    
    global $wpdb;
    $table_status = $wpdb->prefix . 'blog_helper_status';
    $table_wechat = $wpdb->prefix . 'blog_helper_wechat';
    
    $status_data = $wpdb->get_row("SELECT * FROM {$table_status} ORDER BY created DESC LIMIT 1");
    $step_data = $wpdb->get_row("SELECT * FROM {$table_wechat} ORDER BY created DESC LIMIT 1");
    
    $step_num = '';
    $step_date = '';
    $status_text = '';
    $status_pic_url = '';
    
    if ($step_data) {
        $step_num = $step_data->steps;
        $step_date = date('Y-m-d', strtotime($step_data->created));
    }
    
    if ($status_data) {
        $emojiId = $status_data->emojiId;
        $emojiName = $status_data->emojiName;
        $customText = $status_data->customText;
        $status_text = !empty($customText) ? $customText : $emojiName;
        $status_pic_url = blog_helper_get_icon_url($emojiId);
    }
    
    if (!empty($customCSS)) {
        echo '<style type="text/css">' . "\n" . wp_kses_post($customCSS) . "\n" . '</style>' . "\n";
    }
    
    // 针对 [chrison_full] 短代码，根据图标颜色添加反色样式
    if ($icon_color === 'black' && !empty($status_pic_url)) {
        echo '<style type="text/css">.chrison-blog-helper-full .status_pic { filter: brightness(0) invert(0); }</style>';
    }
    
    $html = str_replace(
        ['{step_num}', '{step_date}', '{status_text}', '{status_pic_url}'],
        [$step_num, $step_date, $status_text, $status_pic_url],
        $frontFormat
    );
    
    echo '<div class="chrison-blog-helper-full">' . wp_kses_post($html) . '</div>';
}
//禁用直接底部显示
//add_action('wp_footer', 'blog_helper_render_front', 20);

function blog_helper_render_status() {
    $options = get_option('blog_helper_options');
    $showMyStatus = $options['showMyStatus'];
    $showTime = !empty($options['showTime']) ? $options['showTime'] : 6;
    
    // chrison_status 不进行反色处理，保持原样
    if ($showMyStatus !== '1') {
        return;
    }
    
    global $wpdb;
    $table_status = $wpdb->prefix . 'blog_helper_status';
    $status_data = $wpdb->get_row("SELECT * FROM {$table_status} ORDER BY created DESC LIMIT 1");
    
    if (!$status_data) {
        return;
    }
    
    
    date_default_timezone_set('PRC');
    $created_time = strtotime($status_data->created);
    $current_time = time();
    $mill = $showTime * 60 * 60;
    

    if (($current_time - $created_time) > $mill) {
        return;
    }
    
    $emojiId = $status_data->emojiId;
    $emojiName = $status_data->emojiName;
    $customText = $status_data->customText;
    $text = !empty($customText) ? $customText : $emojiName;
    $iconUrl = blog_helper_get_icon_url($emojiId);
    
    $user = get_user_by('id', 1);
    $avatar_url = $user ? get_avatar_url($user->user_email, array('size' => 96)) : '';
    $plugin_url = BLOG_HELPER_PLUGIN_URL;
    
    echo '<link rel="stylesheet" href="' . esc_url($plugin_url . 'assets/css/status.css') . '" />';
    echo '<div id="chrison-blog-helper-status" class="chrison-blog-helper-status">';
    echo '<div class="chrison-blog-helper-status-gravatar">';
    if ($avatar_url) {
        echo '<img src="' . esc_url($avatar_url) . '" width="48" height="48">';
    }
    echo '</div>';
    echo '<div class="chrison-blog-helper-status-content">';
    echo '<img src="' . esc_url($iconUrl) . '" alt="' . esc_attr($text) . '" />';
    echo '<span>正在' . esc_html($text) . '</span>';
    echo '</div>';
    echo '</div>';
}
//禁用直接底部显示
//add_action('wp_footer', 'blog_helper_render_status', 10);

function blog_helper_get_alone_data() {
    $result = array(
        "step_num" => "",
        "step_short_date" => "",
        "step_full_date" => "",
        "status_text" => "",
        "status_pic_url" => "",
        "status_short_date" => "",
        "status_full_date" => "",
    );
    
    $options = get_option('blog_helper_options');
    $showTime = !empty($options['showTime']) ? $options['showTime'] : 6;

    date_default_timezone_set('PRC');
    
    global $wpdb;
    $table_status = $wpdb->prefix . 'blog_helper_status';
    $table_wechat = $wpdb->prefix . 'blog_helper_wechat';
    
    $status_data = $wpdb->get_row("SELECT * FROM {$table_status} ORDER BY created DESC LIMIT 1");
    $step_data = $wpdb->get_row("SELECT * FROM {$table_wechat} ORDER BY created DESC LIMIT 1");
    
    if ($step_data) {
        $step_time = strtotime($step_data->created);
        $result['step_num'] = $step_data->steps;
        $result['step_short_date'] = date('Y-m-d', $step_time);
        $result['step_full_date'] = date('Y-m-d H:i:s', $step_time);
    }
    
    if ($status_data) {
        $emojiId = $status_data->emojiId;
        $emojiName = $status_data->emojiName;
        $customText = $status_data->customText;
        $text = !empty($customText) ? $customText : $emojiName;
        $status_time = strtotime($status_data->created);
        $current_time = time();
        $mill = $showTime * 60 * 60;
        
        if (($current_time - $status_time) <= $mill) {
            $result['status_text'] = $text;
            $result['status_pic_url'] = blog_helper_get_icon_url($emojiId);
            $result['status_short_date'] = date('Y-m-d', $status_time);
            $result['status_full_date'] = date('Y-m-d H:i:s', $status_time);
        }
    }
    
    return $result;
}

/**
 * 短代码：显示完整的步数和状态信息（使用默认模板）
 * 用法：[blog_helper_info]
 * 参数：
 * - show_step: 是否显示步数 (1/0)
 * - show_status: 是否显示状态 (1/0)
 * - show_status_image: 是否显示状态图标 (1/0)
 * - step_label: 步数标签文字
 * - status_label: 状态标签文字
 * - separator: 分隔符
 * - class: CSS类名
 * - image_size: 图标大小 (如 "20x20" 或 "32,32")
 */
function blog_helper_info_shortcode($atts) {
    $alone_data = blog_helper_get_alone_data();
    $options = get_option('blog_helper_options');
    $icon_color = isset($options['icon_color']) ? $options['icon_color'] : 'white'; // 获取图标颜色设置
    
    $atts = shortcode_atts(array(
        'show_step' => '1',
        'show_status' => '1',
        'show_status_image' => '1',  // 新增：是否显示状态图标
        'step_label' => '今日步数：',
        'status_label' => '当前状态：',
        'separator' => '<br>',
        'class' => 'blog-helper-info',
        'image_size' => '20x20'  // 新增：图标大小
    ), $atts);
    

    // 解析图片大小
    $image_size = explode('x', $atts['image_size']);
    $image_width = isset($image_size[0]) ? intval($image_size[0]) : 20;
    $image_height = isset($image_size[1]) ? intval($image_size[1]) : 20;
    
    $output = '<div class="' . esc_attr($atts['class']) . '">';
    $items = array();
    
    // 显示步数
    if ($atts['show_step'] == '1' && !empty($alone_data['step_num'])) {
        $step_html = '<span class="step-info">';
        $step_html .= esc_html($atts['step_label']);
        $step_html .= '<strong>' . esc_html($alone_data['step_num']) . '</strong>';
        $step_html .= '</span>';
        $items[] = $step_html;
    }
    
    // 显示状态
    if ($atts['show_status'] == '1' && !empty($alone_data['status_text'])) {
        $status_html = '<span class="status-info">';
        $status_html .= esc_html($atts['status_label']);
        
        // 显示状态图标，并根据图标颜色设置添加反色样式
        if ($atts['show_status_image'] == '1' && !empty($alone_data['status_pic_url'])) {
            $status_html .= '<img src="' . esc_url($alone_data['status_pic_url']) . '" ';
            $status_html .= 'width="' . $image_width . '" height="' . $image_height . '" ';
            
            // 根据图标颜色设置添加反色样式
            if ($icon_color === 'black') {
                $status_html .= 'style="vertical-align:middle; margin-right:4px; filter: brightness(0) invert(0);" ';
            } else {
                $status_html .= 'style="vertical-align:middle; margin-right:4px;" ';
            }
            
            $status_html .= 'alt="' . esc_attr($alone_data['status_text']) . '">';
        }
        
        $status_html .= '<strong>' . esc_html($alone_data['status_text']) . '</strong>';
        $status_html .= '</span>';
        $items[] = $status_html;
    }
    
    
    
    // 用分隔符连接所有项目
    $output .= implode($atts['separator'], $items);
    $output .= '</div>';
    
    return $output;
}
add_shortcode('blog_helper_info', 'blog_helper_info_shortcode');

function blog_helper_get_icon_url($emojiId) {
    $plugin_url = BLOG_HELPER_PLUGIN_URL;
    
    $icons = array(
        'xqxf-mzz' => 'assets/status/mzz.png',
        'xqxf-lk' => 'assets/status/lk.png',
        'xqxf-qjl' => 'assets/status/qjl.png',
        'xqxf-dqt' => 'assets/status/dqt.png',
        'xqxf-pb' => 'assets/status/pb.png',
        'xqxf-fd' => 'assets/status/fd.png',
        'xqxf-c' => 'assets/status/c.png',
        'xqxf-emo' => 'assets/status/emo.png',
        'xqxf-hslx' => 'assets/status/hslx.png',
        'xqxf-yqmm' => 'assets/status/yqmm.png',
        'xqxf-bot' => 'assets/status/bot.png',
        'gzxx-bz' => 'assets/status/bz.png',
        'gzxx-cmxx' => 'assets/status/cmxx.png',
        'gzxx-m' => 'assets/status/m.png',
        'gzxx-my' => 'assets/status/my.png',
        'gzxx-cc' => 'assets/status/cc.png',
        'gzxx-fbhj' => 'assets/status/fbhj.png',
        'gzxx-wrms' => 'assets/status/wrms.png',
        'hd-l' => 'assets/status/l.png',
        'hd-dk' => 'assets/status/dk.png',
        'hd-yd' => 'assets/status/yd.png',
        'hd-hkf' => 'assets/status/hkf.png',
        'hd-hnc' => 'assets/status/hnc.png',
        'hd-gf' => 'assets/status/gf.png',
        'hd-dw' => 'assets/status/dw.png',
        'hd-zjsj' => 'assets/status/zjsj.png',
        'hd-zp' => 'assets/status/zp.png',
        'xx-bg' => 'assets/status/bg.png',
        'xx-z' => 'assets/status/z.png',
        'xx-sj' => 'assets/status/sj.png',
        'xx-xm' => 'assets/status/xm.png',
        'xx-lg' => 'assets/status/lg.png',
        'xx-wyx' => 'assets/status/wyx.png',
        'xx-tg' => 'assets/status/tg.png',
    );
    
    if (isset($icons[$emojiId])) {
        return $plugin_url . $icons[$emojiId];
    }
    
    return '';
}

function blog_helper_default_params_code() {
    return '<div class="chrison-blog-helper-full">
  <div class="step_num">{step_num}</div>
  <div class="step_date">{step_date}</div>
  <div class="my_status">
    <div class="status_pic_wrapper">
      <img class="status_pic" src="{status_pic_url}" width="32" height="32">
    </div>
    <span class="status_text">正在{status_text}</span>
  </div>
</div>';
}

function blog_helper_default_css_code() {
    return ".chrison-blog-helper-full { 
  text-align: center; 
  padding: 20px; 
  margin: 0 auto; 
  color: #666; 
} 

.chrison-blog-helper-full .step_num {
  font-size: 24px; 
  font-weight: bold; 
  color: #4CAF50;
} 

.chrison-blog-helper-full .step_date {
  font-size: 12px; 
  color: #999;
}

.chrison-blog-helper-full .my_status {
  display: flex;
  align-items: center;
  justify-content: center;
  margin: 5px 0;
  gap: 8px;
  font-size: 12px; 
  color: #999;
}

.chrison-blog-helper-full .status_pic_wrapper {
  width: 32px;
  height: 32px;
  background-color: #4CAF50;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
}

.chrison-blog-helper-full .status_pic {
  filter: brightness(0) invert(1);
  display: block;
}";
}

function blog_helper_get_alone_code_example() {
    return '<?php 
    $alone_code = blog_helper_get_alone_data(); 
    echo \'微信步数：\'.$alone_code[\'step_num\'].\'<br>\';
    echo \'同步时间：\'.$alone_code[\'step_short_date\'].\'|\'.$alone_code[\'step_full_date\'].\'<br>\';
    echo \'当前状态：\'.\'<img src=\'.$alone_code[\'status_pic_url\'].\' width="28">\'.$alone_code[\'status_text\'].\'<br>\';
    echo \'同步时间：\'.$alone_code[\'status_short_date\'].\'|\'.$alone_code[\'status_full_date\'].\'<br>\';
  ?>';
}

function blog_helper_add_admin_menu() {
    add_options_page(
        'Blog Helper 设置',
        'Blog Helper',
        'manage_options',
        'blog-helper',
        'blog_helper_settings_page'
    );
}
add_action('admin_menu', 'blog_helper_add_admin_menu');

function blog_helper_settings_page() {
    $options = get_option('blog_helper_options');

    if (isset($_POST['blog_helper_save'])) {
        check_admin_referer('blog_helper_settings');
        
        $options['secret_key'] = sanitize_text_field($_POST['secret_key']);
        $options['mid'] = sanitize_text_field($_POST['mid']);
        $options['showMyStatus'] = sanitize_text_field($_POST['showMyStatus']);
        $options['showTime'] = sanitize_text_field($_POST['showTime']);
        $options['icon_color'] = sanitize_text_field($_POST['icon_color']); // 保存图标颜色设置
        $options['frontFormat'] = wp_kses_post($_POST['frontFormat']);
        $options['customCSS'] = wp_kses_post($_POST['customCSS']);
        
        update_option('blog_helper_options', $options);
        echo '<div class="updated"><p>设置已保存</p></div>';
    }
    
    $plugin_url = BLOG_HELPER_PLUGIN_URL;
    $qrcode = $plugin_url . 'assets/qrcode.jpeg';
    ?>
    <div class="wrap">
        <h1>Blog Helper 设置</h1>
        
        <!-- 短代码使用说明区域 -->
        <div class="notice notice-info" style="margin-top: 20px;">
            <h2 style="margin: 0.5em 0;">📌 短代码使用说明</h2>
            <div style="display: flex; flex-wrap: wrap; gap: 20px;">
                <!-- 左侧：短代码列表 -->
                <div style="flex: 2; min-width: 300px;">
                    <h3>🎯 可用短代码</h3>
                    <table class="widefat" style="width: 100%;">
                        <thead>
                            32
                                <th>短代码</th>
                                <th>说明</th>
                                <th>示例</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td><code>[chrison_full]</code></td>
                                <td>显示步数和状态（使用自定义HTML模板）</td>
                                <td><code>[chrison_full]</code></td>
                            </tr>
                            <tr>
                                <td><code>[chrison_status]</code></td>
                                <td>显示状态气泡（需要开启"在网站底部显示我的状态"）</td>
                                <td><code>[chrison_status]</code></td>
                            </tr>
                            <tr>
                                <td><code>[blog_helper_info]</code></td>
                                <td>显示简洁的步数和状态信息</td>
                                <td><code>[blog_helper_info]</code></td>
                            </tr>
                            <tr>
                                <td><code>[blog_helper_info show_step="0"]</code></td>
                                <td>只显示状态信息</td>
                                <td><code>[blog_helper_info show_step="0"]</code></td>
                            </tr>
                            <tr>
                                <td><code>[blog_helper_info image_size="32x32"]</code></td>
                                <td>显示完整信息并自定义图标大小</td>
                                <td><code>[blog_helper_info image_size="32x32"]</code></td>
                            </tr>
                            <tr>
                                <td><code>[blog_helper_info step_label="🚶 步数：" status_label="😊 状态："]</code></td>
                                <td>自定义标签文字</td>
                                <td><code>[blog_helper_info step_label="步数：" status_label="状态："]</code></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                
                <!-- 右侧：高级用法 -->
                <div style="flex: 1; min-width: 250px;">
                    <h3>⚙️ 高级用法（配合模板）</h3>
                    <p>如果需要更灵活的控制，可以使用PHP函数：</p>
                    <pre style="background: #f1f1f1; padding: 10px; overflow: auto;"><code>&lt;?php 
$data = blog_helper_get_alone_data(); 
// 显示步数
echo $data['step_num'];
// 显示状态文字
echo $data['status_text'];
// 显示状态图标
echo '&lt;img src="' . $data['status_pic_url'] . '"&gt;';
?&gt;</code></pre>
                    <p><strong>可用字段：</strong><br>
                    step_num, step_short_date, step_full_date,<br>
                    status_text, status_pic_url, status_short_date, status_full_date</p>
                </div>
            </div>
            
            <!-- 详细示例区域 -->
            <div style="margin-top: 15px; padding-top: 10px; border-top: 1px solid #ccc;">
                <h3>💡 使用示例</h3>
                <div style="display: flex; flex-wrap: wrap; gap: 20px;">
                    <div style="flex: 1;">
                        <strong>在文章/页面中使用：</strong>
                        <pre style="background: #f1f1f1; padding: 10px;">今天走了 [blog_helper_info show_step="1" show_status="0"] 步</pre>
                        <p><em>效果：今天走了 12345 步</em></p>
                    </div>
                    <div style="flex: 1;">
                        <strong>自定义样式：</strong>
                        <pre style="background: #f1f1f1; padding: 10px;">[blog_helper_info class="my-custom-class"]</pre>
                        <p><em>然后添加自定义CSS样式</em></p>
                    </div>
                    <div style="flex: 1;">
                        <strong>使用分隔符：</strong>
                        <pre style="background: #f1f1f1; padding: 10px;">[blog_helper_info separator=" | "]</pre>
                        <p><em>效果：今日步数：12345 | 当前状态：思考中</em></p>
                    </div>
                </div>
            </div>
        </div>
        
        <form method="post">
            <?php wp_nonce_field('blog_helper_settings'); ?>
            <table class="form-table">
                 <tr>
                    <th scope="row">接口保护密钥</th>
                    <td>
                        <input type="text" name="secret_key" value="<?php echo esc_attr($options['secret_key']); ?>" class="regular-text">
                        <p class="description">自动生成。也可以自行填写。请务必设置你的密钥，防止他人非法调用接口。将此密钥复制到小程序"我的"=>"插件密钥"输入框中。</p>
                        <?php if (file_exists(str_replace(plugin_dir_url(__FILE__), plugin_dir_path(__FILE__), $qrcode))): ?>
                        <p style="text-align:center"><img src="<?php echo esc_url($qrcode); ?>" width="180"></p>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row">分类ID</th>
                    <td>
                        <input type="text" name="mid" value="<?php echo esc_attr($options['mid']); ?>" class="regular-text">
                        <p class="description">用于小程序快速发布说说/时光机/碎语/心情时的文章所属分类。</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">在网站底部显示"我的状态"</th>
                    <td>
                        <label><input type="radio" name="showMyStatus" value="1" <?php checked($options['showMyStatus'], '1'); ?>> 显示</label>
                        <label><input type="radio" name="showMyStatus" value="0" <?php checked($options['showMyStatus'], '0'); ?>> 隐藏</label>
                        <p class="description">状态图标和文字由小程序设置后推送显示。提示：如需在页面中显示状态，请使用短代码 <code>[chrison_status]</code></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">显示时长</th>
                    <td>
                        <input type="text" name="showTime" value="<?php echo esc_attr($options['showTime']); ?>" class="small-text">
                        <p class="description">输入显示状态气泡的时长（单位：小时）</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">图标颜色</th>
                    <td>
                        <label><input type="radio" name="icon_color" value="white" <?php checked($options['icon_color'], 'white'); ?>> 白色</label>
                        <label><input type="radio" name="icon_color" value="black" <?php checked($options['icon_color'], 'black'); ?>> 黑色</label>
                        <p class="description">默认白色，选择黑色则对 <code>[chrison_full]</code> 和 <code>[blog_helper_info]</code> 的图标进行反色处理。<code>[chrison_status]</code> 不受此设置影响。</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">方式一：变量参数替换并格式化</th>
                    <td>
                        <textarea name="frontFormat" rows="10" cols="50" class="large-text"><?php echo esc_textarea($options['frontFormat']); ?></textarea>
                        <p class="description">微信步数 => {step_num} 步数更新日期 => {step_date} 状态图片 => {status_pic_url} 状态文字 => {status_text}</p>
                        <p class="description"><strong>短代码：</strong> <code>[chrison_full]</code> 可在任意页面/文章中使用此模板</p>
                    </td>
                </tr>
                
                
                <tr>
                    <th scope="row">方式二：独立获取并使用</th>
                    <td>
                        <textarea rows="15" cols="50" class="large-text" readonly><?php echo esc_textarea(blog_helper_get_alone_code_example()); ?></textarea>
                        <p class="description"><strong>短代码替代方案：</strong> 使用 <code>[blog_helper_info]</code> 快速显示步数和状态信息</p>
                        <p class="description">如需更灵活的控制，可使用上述PHP代码直接调用 <code>blog_helper_get_alone_data()</code> 函数</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">状态气泡短代码</th>
                    <td>
                        <p><strong>短代码：</strong> <code>[chrison_status]</code></p>
                        <p class="description">显示当前状态气泡（需要先在设置中开启"在网站底部显示我的状态"）</p>
                        <p class="description"><strong>提示：</strong> 如果不希望在底部自动显示，可以取消"在网站底部显示"的勾选，然后手动在需要的位置添加 <code>[chrison_status]</code> 短代码</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">自定义CSS</th>
                    <td>
                        <textarea name="customCSS" rows="10" cols="50" class="large-text"><?php echo esc_textarea($options['customCSS']); ?></textarea>
                        <p class="description">自定义样式，适用于 <code>[chrison_full]</code> 短代码显示的样式</p>
                    </td>
                </tr>
            </table>
            <p class="submit">
                <input type="submit" name="blog_helper_save" class="button-primary" value="保存设置">
            </p>
        </form>
    </div>
    <?php
}

function blog_helper_admin_notice() {
    global $wpdb;
    $table_wechat = $wpdb->prefix . 'blog_helper_wechat';
    $step = $wpdb->get_row("SELECT * FROM {$table_wechat} ORDER BY created DESC LIMIT 1");
    
    if ($step === null) {
        $info = '未获取到数据，请先访问小程序并同步微信运动数据';
    } else {
        $date = date('Y-m-d', strtotime($step->created));
        $info = $date . ' 运动了 ' . $step->steps . ' 步';
    }
    
    echo '<div class="notice notice-info"><p>' . esc_html($info) . '</p></div>';
}
add_action('admin_notices', 'blog_helper_admin_notice');