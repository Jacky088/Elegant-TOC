<?php
/**
 * Plugin Name: Elegant TOC
 * Plugin URI: https://github.com/Jacky088/Elegant-TOC
 * Description: 优雅的文章目录插件，自动生成美观的文章目录，支持平滑滚动和高亮显示
 * Version: 1.9.2
 * Author: 木木
 * Author URI: https://github.com/Jacky088/Elegant-TOC
 * License: GPL v2 or later
 * Text Domain: elegant-toc
 * Domain Path: /languages
 * Requires at least: 5.0
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) {
    exit;
}

class Elegant_TOC {
    private static $instance = null;
    const VERSION = '1.9.2';

    /** 惰性计算的资源版本号缓存（key 为 assets/ 下的文件名） */
    private $asset_vers = array();

    /** insert_toc 是否已执行（保留向下兼容） */
    private $toc_inserted = false;

    /** 已插入目录的文章 ID 记录（防止多循环或提前渲染串扰） */
    private $inserted_posts = array();

    /** 短代码传入的自定义标题（若有），供 generate_toc 使用 */
    private $shortcode_title = null;

    /** 缓存的选项数据，避免重复查询数据库 */
    private $cached_options = null;

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // 国际化
        add_action('init', array($this, 'load_textdomain'));

        // 短代码（前台与编辑器均需注册）
        add_shortcode('elegant_toc', array($this, 'render_shortcode'));

        if (is_admin()) {
            add_action('admin_menu', array($this, 'add_admin_menu'));
            add_action('admin_init', array($this, 'register_settings'));
            add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));
            add_action('add_meta_boxes', array($this, 'add_post_meta_box'));
            add_action('save_post', array($this, 'save_post_meta_box'));
            add_filter('plugin_action_links_' . plugin_basename(__FILE__), array($this, 'add_plugin_action_links'));
            return;
        }

        // 前台
        add_filter('the_content', array($this, 'insert_toc'), 20);
        add_action('wp_enqueue_scripts', array($this, 'maybe_enqueue_assets'), 99);
    }

    /* ------------------------------------------------------------------ */
    /*  国际化                                                              */
    /* ------------------------------------------------------------------ */

    public function load_textdomain() {
        load_plugin_textdomain('elegant-toc', false, dirname(plugin_basename(__FILE__)) . '/languages');
    }

    /* ------------------------------------------------------------------ */
    /*  资源加载（统一入口，按需加载）                                         */
    /* ------------------------------------------------------------------ */

    /**
     * 在 wp_enqueue_scripts 阶段预判是否需要加载资源。
     * 因为此时 the_content 尚未执行，用 should_load_on_page() 预判。
     */
    public function maybe_enqueue_assets() {
        if (!$this->should_load_on_page()) {
            return;
        }
        $this->enqueue_assets();
    }

    /**
     * 资源版本号（含 filemtime）：首次使用时才 stat 文件系统，
     * 避免构造函数在每个请求（含 admin/AJAX）都产生固定开销
     */
    private function asset_ver($file) {
        if (!isset($this->asset_vers[$file])) {
            $path = plugin_dir_path(__FILE__) . 'assets/' . $file;
            $this->asset_vers[$file] = self::VERSION . '.' . (file_exists($path) ? filemtime($path) : time());
        }
        return $this->asset_vers[$file];
    }

    /**
     * 统一的资源加载方法（CSS + JS）
     */
    private function enqueue_assets() {
        if (wp_style_is('elegant-toc', 'enqueued')) {
            return;
        }
        wp_enqueue_style('elegant-toc', plugins_url('assets/style.css', __FILE__), array(), $this->asset_ver('style.css'));
        wp_enqueue_script('elegant-toc', plugins_url('assets/script.js', __FILE__), array(), $this->asset_ver('script.js'), true);
    }

    public function enqueue_admin_assets($hook) {
        if ($hook !== 'settings_page_elegant-toc') {
            return;
        }
        wp_enqueue_style('elegant-toc-admin', plugins_url('assets/admin.css', __FILE__), array(), $this->asset_ver('admin.css'));
        wp_enqueue_style('elegant-toc', plugins_url('assets/style.css', __FILE__), array(), $this->asset_ver('style.css'));
        wp_enqueue_script('elegant-toc-admin', plugins_url('assets/admin.js', __FILE__), array(), $this->asset_ver('admin.js'), true);
        wp_localize_script('elegant-toc-admin', 'elegantTocAdmin', array(
            'confirmReset' => __('确定要将所有设置恢复为默认值吗？点击保存后生效。', 'elegant-toc'),
        ));
    }

    private function should_load_on_page() {
        if (!is_singular() || is_feed()) {
            return false;
        }

        $post = get_post();
        if (!$post) {
            return false;
        }

        // 显式包含短代码的文章（即使在首页也加载样式）
        if (has_shortcode($post->post_content, 'elegant_toc')) {
            return true;
        }

        // 默认不在博客首页自动加载
        if (is_front_page()) {
            return false;
        }

        $options = $this->get_options();
        if (empty($options['enabled'])) {
            return false;
        }

        // 单篇禁用
        if ($this->is_post_disabled($post->ID)) {
            return false;
        }

        // 仅自动应用到指定文章类型
        $post_types = $this->get_supported_post_types();
        if (!in_array($post->post_type, $post_types, true)) {
            return false;
        }

        return true;
    }

    private function get_supported_post_types() {
        $options = $this->get_options();
        $post_types = (isset($options['post_types']) && is_array($options['post_types'])) ? $options['post_types'] : array('post', 'page');
        return (array) apply_filters('elegant_toc_post_types', $post_types);
    }

    private function is_post_disabled($post_id) {
        // 添加类型验证，防止无效输入
        $post_id = absint($post_id);
        if ($post_id < 1) {
            return false;
        }
        // 新版使用带前缀的 key；旧版及手动添加的自定义字段 disable_toc 仍被兼容读取
        if (get_post_meta($post_id, '_elegant_toc_disabled', true) === '1') {
            return true;
        }
        return get_post_meta($post_id, 'disable_toc', true) === '1';
    }

    /* ------------------------------------------------------------------ */
    /*  目录插入                                                             */
    /* ------------------------------------------------------------------ */

    public function insert_toc($content) {
        if (is_admin() || is_feed() || (!is_singular() && !is_front_page())) {
            return $content;
        }

        // 防止在 wp_head 阶段（如 Yoast SEO、Rank Math 提前调用 the_content 生成 meta 摘要）被截胡
        if (doing_action('wp_head')) {
            return $content;
        }

        $post = get_post();
        if (!$post) {
            // the_content 可能被主题/构建器在主循环之外调用，此时无文章上下文
            return $content;
        }

        $post_id = $post->ID;
        if ($this->is_post_disabled($post_id)) {
            return $content;
        }

        // 防止同篇文章重复插入
        if (isset($this->inserted_posts[$post_id])) {
            return $content;
        }

        $has_shortcode = has_shortcode($post->post_content, 'elegant_toc');

        // 在首页若未显式使用短代码，则不自动插入
        if (is_front_page() && !$has_shortcode) {
            return $content;
        }

        $options     = $this->get_options();
        $auto_insert = !empty($options['enabled']);

        // 如果既没有启用自动插入也没有使用短代码，则直接返回
        if (!$auto_insert && !$has_shortcode) {
            return $content;
        }

        // 非主循环且非主查询时，若无短代码则不自动插入（避免污染侧栏、相关推荐等次级循环）
        if (!$has_shortcode && (!in_the_loop() || !is_main_query())) {
            return $content;
        }

        // 检查当前文章类型是否在用户选择的范围内（仅在自动插入时检查）
        if ($auto_insert && !$has_shortcode) {
            $post_types = $this->get_supported_post_types();
            if (!in_array($post->post_type, $post_types, true)) {
                return $content;
            }
        }

        $result   = $this->extract_and_annotate_headings($content, $options['heading_levels']);
        $headings = $result['headings'];

        if (count($headings) < $options['min_headings']) {
            // 标题数量不足：若存在短代码占位符则清理掉，保留未被修改污染的原始正文
            if ($has_shortcode) {
                return str_replace('<div class="elegant-toc-placeholder" aria-hidden="true"></div>', '', $content);
            }
            return $content;
        }

        // 仅在标题数达标后，才应用注入了 id 和 class 的新正文
        $content = $result['content'];

        $this->inserted_posts[$post_id] = true;
        $this->toc_inserted = true;

        // 确保资源已加载（部分主题 the_content 时 scripts 已跑完）
        $this->enqueue_assets();

        $toc = $this->generate_toc($headings);

        // 标题用完即清，避免在多文章循环中串用
        $this->shortcode_title = null;

        // 如果内容中包含短代码，则替换短代码位置
        if ($has_shortcode) {
            return $this->replace_shortcode_once($content, $toc);
        }

        // 始终将目录置于文章内容顶部内联显示
        return $toc . $content;
    }

    /**
     * 短代码渲染（实际在 insert_toc 中替换为真实目录）
     * 直接调用时返回一个占位符，保证在 RSS/Feed 等场景也有合理输出。
     */
    public function render_shortcode($attrs = array(), $_content = '') {
        // 在 Feed/RSS 中不输出占位符：insert_toc 会在 is_feed() 时提前退出，
        // 否则这里的占位 div 会原样泄露到订阅源
        if (is_feed()) {
            return '';
        }

        $attrs = shortcode_atts(array(
            'title' => __('文章目录', 'elegant-toc'),
        ), $attrs, 'elegant_toc');

        // 清理属性值，防止 XSS
        $title = sanitize_text_field($attrs['title']);

        // 记录自定义标题，供 insert_toc / generate_toc 使用
        if ($title !== '') {
            $this->shortcode_title = $title;
        }

        // 块状占位符，避免被 wpautop 包裹在 <p> 中
        return '<div class="elegant-toc-placeholder" aria-hidden="true"></div>';
    }

    /**
     * 将短代码占位符替换为真实目录（仅替换第一次出现）
     */
    private function replace_shortcode_once($content, $toc) {
        $placeholder = '<div class="elegant-toc-placeholder" aria-hidden="true"></div>';
        $pos = strpos($content, $placeholder);
        if ($pos === false) {
            // 兜底：若占位符被其他过滤器移除，则放到内容开头
            return $toc . $content;
        }
        $replaced = substr_replace($content, $toc, $pos, strlen($placeholder));
        // 清理同一篇文章中可能存在的其余重复短代码占位符
        return str_replace($placeholder, '', $replaced);
    }

    private function get_options() {
        // 使用缓存避免重复数据库查询
        if ($this->cached_options !== null) {
            return $this->cached_options;
        }

        $options = get_option('elegant_toc_options');
        if (!is_array($options)) {
            $options = array();
        }

        $this->cached_options = array(
            'enabled'        => array_key_exists('enabled', $options) ? (bool) $options['enabled'] : true,
            'min_headings'   => isset($options['min_headings']) ? max(1, intval($options['min_headings'])) : 3,
            'scroll_offset'  => isset($options['scroll_offset']) ? max(0, min(500, intval($options['scroll_offset']))) : 0,
            'heading_levels' => (!empty($options['heading_levels']) && is_array($options['heading_levels']))
                ? $options['heading_levels']
                : array('h2', 'h3', 'h4'),
            'color_theme'    => (!empty($options['color_theme']) && is_string($options['color_theme']))
                ? $options['color_theme']
                : 'light',
            'post_types'     => (isset($options['post_types']) && is_array($options['post_types']))
                ? $options['post_types']
                : array('post', 'page'),
        );

        return $this->cached_options;
    }

    /**
     * 允许使用的色彩主题
     */
    public function get_allowed_color_themes() {
        return array('auto', 'light', 'blue', 'green', 'purple', 'orange', 'dark');
    }

    /**
     * 提取标题并写入唯一 id（与目录 href 一一对应）
     * 不再内联 scroll-margin-top，改由 CSS 类 .elegant-toc-heading 统一控制
     * 性能优化：使用 array_flip 将 $levels 转为哈希表，实现 O(1) 查找
     */
    private function extract_and_annotate_headings($content, $levels) {
        $headings    = array();
        $used_ids    = array();
        $code_blocks = array();

        // 屏蔽 <pre>、<code>、<script>、<style> 代码块，防止误解析技术教程代码中的 h2-h6
        $masked_content = preg_replace_callback('/<(pre|code|script|style)(\s[^>]*)?>.*?<\/\1>/is', function ($match) use (&$code_blocks) {
            $placeholder = '<!--ELEGANT_TOC_MASK_' . count($code_blocks) . '-->';
            $code_blocks[$placeholder] = $match[0];
            return $placeholder;
        }, $content);

        if ($masked_content === null) {
            return array('headings' => array(), 'content' => $content);
        }

        $pattern    = '/<(h[2-6])(\s[^>]*)?>(.*?)<\/\1>/is';
        $levels_map = array_flip($levels);

        $annotated_content = preg_replace_callback($pattern, function ($m) use ($levels_map, &$headings, &$used_ids) {
            $tag   = strtolower($m[1]);
            $attrs = isset($m[2]) ? $m[2] : '';
            $inner = $m[3];
            $text  = trim(wp_strip_all_tags($inner));

            // 使用 isset 替代 in_array，性能更优
            if (!isset($levels_map[$tag]) || $text === '') {
                return $m[0];
            }

            $level = intval(substr($tag, 1));

            if (preg_match('/\sid=(["\'])([^"\']+)\1/i', $attrs, $im)) {
                $raw_id       = $im[2];
                $sanitized_id = trim(sanitize_text_field($raw_id));
                if ($sanitized_id === '') {
                    $id = $this->unique_id($text, $used_ids);
                } else {
                    $id = $sanitized_id;
                }
                $needs_attr_update = ($id !== $raw_id);
                // 原生 id 冲突时追加后缀，避免锚点重复导致跳转与高亮错乱
                if (isset($used_ids[$id])) {
                    $base = $id;
                    $n    = 2;
                    do {
                        $id = $base . '-' . $n;
                        $n++;
                    } while (isset($used_ids[$id]));
                    $needs_attr_update = true;
                }
                if ($needs_attr_update) {
                    // 必须用回调替换而非替换串：$id 来自文章内容，若含 $ 或 \
                    // 会被 preg_replace 当作反向引用解释，产出畸形 id 且与目录 href 不一致
                    $attrs = preg_replace_callback(
                        '/\sid=(["\'])[^"\']+\1/i',
                        function ($m2) use ($id) {
                            return ' id="' . esc_attr($id) . '"';
                        },
                        $attrs,
                        1
                    );
                }
            } else {
                $id = $this->unique_id($text, $used_ids);
                $attrs = rtrim($attrs) . ' id="' . esc_attr($id) . '"';
            }

            // 添加 CSS 类用于 scroll-margin 控制（合并已有 class，避免 HTML5 重复 class 属性语法错误）
            if (strpos($attrs, 'elegant-toc-heading') === false) {
                if (preg_match('/\bclass=(["\'])([^"\']*)\1/i', $attrs)) {
                    $attrs = preg_replace_callback('/\bclass=(["\'])([^"\']*)\1/i', function ($m_cls) {
                        $quote            = $m_cls[1];
                        $existing_classes = trim($m_cls[2]);
                        return ' class=' . $quote . ($existing_classes !== '' ? $existing_classes . ' ' : '') . 'elegant-toc-heading' . $quote;
                    }, $attrs, 1);
                } else {
                    $attrs = rtrim($attrs) . ' class="elegant-toc-heading"';
                }
            }

            $used_ids[$id] = true;
            $headings[]    = array('level' => $level, 'text' => $text, 'id' => $id);

            return '<' . $tag . $attrs . '>' . $inner . '</' . $tag . '>';
        }, $masked_content);

        if ($annotated_content === null) {
            return array('headings' => array(), 'content' => $content);
        }

        // 还原之前屏蔽的代码块
        if (!empty($code_blocks)) {
            $annotated_content = strtr($annotated_content, $code_blocks);
        }

        return array('headings' => $headings, 'content' => $annotated_content);
    }

    private function unique_id($text, &$used) {
        $base = sanitize_title($text);
        if ($base === '') {
            $base = 'h-' . substr(md5($text), 0, 8);
        }
        $id = 'toc-' . $base;
        $n  = 2;
        while (isset($used[$id])) {
            $id = 'toc-' . $base . '-' . $n;
            $n++;
        }
        return $id;
    }

    /**
     * 生成目录 HTML — 极简结构，样式全部由 CSS 控制
     */
    private function generate_toc($headings) {
        $options = $this->get_options();
        $theme   = !empty($options['color_theme']) ? sanitize_text_field($options['color_theme']) : 'light';
        $title   = !empty($this->shortcode_title) ? $this->shortcode_title : __('文章目录', 'elegant-toc');

        $toc  = '<!-- Elegant TOC v' . esc_html(self::VERSION) . ' -->';
        $toc .= '<nav class="elegant-toc" id="elegant-toc"';
        $toc .= ' data-et-ver="' . esc_attr(self::VERSION) . '"';
        // 后台设置或开发者过滤器强制指定滚动偏移（px），JS 读取 data-et-offset
        $configured_offset = !empty($options['scroll_offset']) ? intval($options['scroll_offset']) : 0;
        $forced_offset     = intval(apply_filters('elegant_toc_scroll_offset', $configured_offset));
        if ($forced_offset > 0) {
            $toc .= ' data-et-offset="' . esc_attr($forced_offset) . '"';
        }
        if ('auto' !== $theme) {
            $toc .= ' data-et-theme="' . esc_attr($theme) . '"';
        }
        $toc .= ' aria-label="' . esc_attr($title) . '">';

        // 移动端触发按钮（小屏时悬浮在左下角）
        $toc .= '<button type="button" class="elegant-toc-trigger" aria-label="' . esc_attr__('打开目录', 'elegant-toc') . '" title="' . esc_attr($title) . '" data-tooltip="' . esc_attr($title) . '" aria-expanded="false" aria-controls="elegant-toc-panel">';
        $toc .= '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:block;">';
        $toc .= '<line x1="3" y1="6" x2="21" y2="6"></line><line x1="3" y1="12" x2="21" y2="12"></line><line x1="3" y1="18" x2="21" y2="18"></line>';
        $toc .= '</svg>';
        $toc .= '</button>';

        // 目录面板（桌面侧边栏 / 移动浮层共用）
        $toc .= '<div class="elegant-toc-panel" id="elegant-toc-panel">';

        $toc .= '<div class="elegant-toc-header">';
        $toc .= '<div class="elegant-toc-header-left">';

        // 极简图标
        $toc .= '<span class="elegant-toc-icon" aria-hidden="true">';
        $toc .= '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" style="display:block;">';
        $toc .= '<line x1="8" y1="6" x2="21" y2="6"></line><line x1="8" y1="12" x2="21" y2="12"></line><line x1="8" y1="18" x2="21" y2="18"></line>';
        $toc .= '<line x1="3" y1="6" x2="3.01" y2="6"></line><line x1="3" y1="12" x2="3.01" y2="12"></line><line x1="3" y1="18" x2="3.01" y2="18"></line>';
        $toc .= '</svg></span>';

        $toc .= '<span class="elegant-toc-title">' . esc_html($title) . '</span>';
        $toc .= '</div>';

        // 折叠按钮
        $toc .= '<button type="button" class="elegant-toc-toggle" aria-label="' . esc_attr__('折叠目录', 'elegant-toc') . '" aria-expanded="true">';
        $toc .= '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:block;"><polyline points="18 15 12 9 6 15"></polyline></svg>';
        $toc .= '</button>';

        // 移动端关闭按钮
        $toc .= '<button type="button" class="elegant-toc-mobile-close" aria-label="' . esc_attr__('关闭目录', 'elegant-toc') . '">';
        $toc .= '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:block;"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>';
        $toc .= '</button>';

        $toc .= '</div>';

        $toc .= '<ul class="elegant-toc-list">';

        $min_level = min(array_column($headings, 'level'));

        foreach ($headings as $h) {
            $indent = max(0, min(3, $h['level'] - $min_level));

            $toc .= '<li class="elegant-toc-item elegant-toc-level-' . $indent . '">';
            $toc .= '<a class="elegant-toc-link" href="#' . esc_attr($h['id']) . '"';
            $toc .= ' data-toc-target="' . esc_attr($h['id']) . '"';
            $toc .= ' aria-label="' . esc_attr(sprintf(__('跳转到：%s', 'elegant-toc'), $h['text'])) . '"';
            $toc .= ' title="' . esc_attr($h['text']) . '">';
            $toc .= '<span class="elegant-toc-bullet" aria-hidden="true"></span>';
            $toc .= '<span class="elegant-toc-text">' . esc_html($h['text']) . '</span>';
            $toc .= '</a></li>';
        }

        $toc .= '</ul></div></nav>';

        return $toc;
    }

    /* ------------------------------------------------------------------ */
    /*  单篇控制（元数据框）                                                  */
    /* ------------------------------------------------------------------ */

    public function add_post_meta_box() {
        $post_types = $this->get_supported_post_types();
        foreach ($post_types as $post_type) {
            add_meta_box(
                'elegant_toc_meta_box',
                __('Elegant TOC', 'elegant-toc'),
                array($this, 'render_post_meta_box'),
                $post_type,
                'side',
                'default'
            );
        }
    }

    public function render_post_meta_box($post) {
        wp_nonce_field('elegant_toc_meta_box', 'elegant_toc_meta_box_nonce');
        $disabled = $this->is_post_disabled($post->ID);
        ?>
        <p>
            <label>
                <input type="checkbox" name="disable_toc" value="1" <?php checked($disabled, true); ?> />
                <?php esc_html_e('在此文章/页面中禁用目录', 'elegant-toc'); ?>
            </label>
        </p>
        <p class="description">
            <?php esc_html_e('勾选后，本文将不会自动显示 Elegant TOC 目录。', 'elegant-toc'); ?>
        </p>
        <?php
    }

    public function save_post_meta_box($post_id) {
        if (!isset($_POST['elegant_toc_meta_box_nonce'])) {
            return;
        }
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['elegant_toc_meta_box_nonce'])), 'elegant_toc_meta_box')) {
            return;
        }
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }
        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        if (isset($_POST['disable_toc']) && wp_unslash($_POST['disable_toc']) === '1') {
            update_post_meta($post_id, '_elegant_toc_disabled', '1');
            delete_post_meta($post_id, 'disable_toc');
        } else {
            delete_post_meta($post_id, '_elegant_toc_disabled');
            // 同时清理旧 key：手动添加的 disable_toc 字段若不清理，取消勾选后仍会禁用目录
            delete_post_meta($post_id, 'disable_toc');
        }
    }

    /* ------------------------------------------------------------------ */
    /*  后台设置                                                             */
    /* ------------------------------------------------------------------ */

    public function add_admin_menu() {
        add_options_page(
            __('Elegant TOC 设置', 'elegant-toc'),
            'Elegant TOC',
            'manage_options',
            'elegant-toc',
            array($this, 'render_settings_page')
        );
    }

    /**
     * 在插件列表页增加“设置”入口
     */
    public function add_plugin_action_links($links) {
        $settings_link = '<a href="' . esc_url(admin_url('options-general.php?page=elegant-toc')) . '">' . __('设置', 'elegant-toc') . '</a>';

        $ordered = array();
        foreach ($links as $key => $value) {
            $ordered[$key] = $value;
            // 在「停用」之后插入「设置」
            if ($key === 'deactivate') {
                $ordered['settings'] = $settings_link;
            }
        }

        // 兜底：若链接中没有停用入口，则放到末尾
        if (!isset($ordered['settings'])) {
            $ordered['settings'] = $settings_link;
        }

        return $ordered;
    }

    public function register_settings() {
        register_setting(
            'elegant_toc_options',
            'elegant_toc_options',
            array($this, 'sanitize_options')
        );
    }

    /**
     * 选项清理/验证回调
     */
    public function sanitize_options($input) {
        if (!is_array($input)) {
            $input = array();
        }
        $clean = array();
        $clean['enabled'] = !empty($input['enabled']);
        $clean['min_headings']  = max(1, min(10, intval(isset($input['min_headings']) ? $input['min_headings'] : 3)));
        $clean['scroll_offset'] = isset($input['scroll_offset']) ? max(0, min(500, intval($input['scroll_offset']))) : 0;

        $allowed_levels = array('h2', 'h3', 'h4', 'h5', 'h6');
        $clean['heading_levels'] = array();
        if (!empty($input['heading_levels']) && is_array($input['heading_levels'])) {
            foreach ($input['heading_levels'] as $level) {
                $level = sanitize_text_field($level);
                if (in_array($level, $allowed_levels, true)) {
                    $clean['heading_levels'][] = $level;
                }
            }
        }
        if (empty($clean['heading_levels'])) {
            $clean['heading_levels'] = array('h2');
        }

        $allowed_themes = $this->get_allowed_color_themes();
        $clean['color_theme'] = 'light';
        if (!empty($input['color_theme'])) {
            $theme = sanitize_text_field($input['color_theme']);
            if (in_array($theme, $allowed_themes, true)) {
                $clean['color_theme'] = $theme;
            }
        }

        // 验证文章类型
        $clean['post_types'] = array();
        if (!empty($input['post_types']) && is_array($input['post_types'])) {
            $all_post_types = get_post_types(array('public' => true), 'names');
            foreach ($input['post_types'] as $post_type) {
                $post_type = sanitize_text_field($post_type);
                // 验证是否为有效的公开文章类型，且排除附件
                if (in_array($post_type, $all_post_types, true) && $post_type !== 'attachment') {
                    $clean['post_types'][] = $post_type;
                }
            }
        }
        // 若未选择任何类型且非设置表单提交（例如首次插件初始化），默认使用 post 和 page
        if (empty($clean['post_types']) && !isset($input['min_headings'])) {
            $clean['post_types'] = array('post', 'page');
        }

        return $clean;
    }

    public function render_settings_page() {
        $options = $this->get_options();
        include plugin_dir_path(__FILE__) . 'admin/settings-page.php';
    }
}

Elegant_TOC::get_instance();
