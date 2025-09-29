<?php
/**
 * Plugin Name: MU Plugin Manager
 * Description: Manager visual para activar/desactivar MU-plugins (multisite o single) y abrir su Configuración. Requiere que cada MU-plugin añada una guardia al inicio o consulte mu_pm_is_active().
 * Version: 1.4.2
 * Author: Dani Jurado
 * Network: true
 * Single: true
 */

if (!defined('ABSPATH')) exit;

if (!class_exists('MU_Plugin_Manager')):

class MU_Plugin_Manager {

    private $mu_dir;
    private $is_network;

    /* ===== Singleton ===== */
    private static $instance = null;
    public static function instance() {
        if (!self::$instance) self::$instance = new self();
        return self::$instance;
    }

    public function __construct() {
        $this->mu_dir     = trailingslashit(WPMU_PLUGIN_DIR);
        $this->is_network = function_exists('is_multisite') && is_multisite();
        $this->boot();
    }

    private function boot() {
        // API pública para que los MU-plugins consulten si están activos (definida muy temprano)
        if (!function_exists('mu_pm_is_active')) {
            function mu_pm_is_active($file_basename) {
                return MU_Plugin_Manager::instance()->is_active_for_current_blog($file_basename);
            }
        }

        // Menús
        if ($this->is_network) {
            add_action('network_admin_menu', [$this, 'add_menu_network']);
        } else {
            add_action('admin_menu', [$this, 'add_menu_single']);
        }

        // Estilos
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_styles']);
    }

    /* ===== Persistencia ===== */

    // Single: lista de basenames activos
    private function get_single_active() {
        return (array) get_option('mu_pm_active', []);
    }
    private function save_single_active($list) {
        $list = array_values(array_unique(array_map('sanitize_text_field', (array)$list)));
        update_option('mu_pm_active', $list);
    }

    // Multisite: lista de basenames activos en toda la red
    private function get_network_active() {
        return (array) get_site_option('mu_pm_network_active', []);
    }
    private function save_network_active($list) {
        $list = array_values(array_unique(array_map('sanitize_text_field', (array)$list)));
        update_site_option('mu_pm_network_active', $list);
    }

    /* ===== API para MU-plugins ===== */
    public function is_active_for_current_blog($file_basename) {
        if ($this->is_network) {
            $list = $this->get_network_active(); // activa en toda la red si está en la lista
            return in_array($file_basename, $list, true);
        }
        // single
        $list = $this->get_single_active();
        return in_array($file_basename, $list, true);
    }

    /* ===== Descubrir plugins en mu-plugins/ ===== */
    private function list_mu_php_files() {
        $items = [];
        foreach (@scandir($this->mu_dir) ?: [] as $file) {
            if ($file === '.' || $file === '..') continue;
            if (substr($file, -4) !== '.php') continue;
            if ($file === basename(__FILE__)) continue; // excluir al manager
            $items[] = $file;
        }
        sort($items);
        return $items;
    }

    /* ===== UI ===== */

    public function add_menu_network() {
        add_menu_page(
            'MU Plugins Red',
            'MU Plugins Red',
            'manage_network_options',
            'mu-pm-network',
            [$this, 'render_network_list'],
            'dashicons-networking',
            60
        );

        add_submenu_page(
            'mu-pm-network',
            'Configurar MU Plugin',
            'Configuración',
            'manage_network_options',
            'mu-pm-config',
            [$this, 'render_config_page']
        );
    }

    public function add_menu_single() {
        add_menu_page(
            'MU Plugins',
            'MU Plugins',
            'manage_options',
            'mu-pm-single',
            [$this, 'render_single_list'],
            'dashicons-admin-plugins',
            60
        );

        add_submenu_page(
            'mu-pm-single',
            'Configurar MU Plugin',
            'Configuración',
            'manage_options',
            'mu-pm-config',
            [$this, 'render_config_page']
        );
    }

    public function enqueue_admin_styles($hook) {
        // Hooks posibles para nuestras pantallas (single o red)
        $allowed = [
            'toplevel_page_mu-pm-network',
            'toplevel_page_mu-pm-single',
            'mu-plugins_page_mu-pm-config',
            'network_page_mu-pm-config',
        ];
        if (!in_array($hook, $allowed, true)) return;
        ?>
        <style>
        .mu-plugins-container{background:#fff;border:1px solid #ccd0d4;border-radius:4px;margin:20px 0;padding:0}
        .mu-plugins-header{background:#f8f9fa;border-bottom:1px solid #e5e5e5;padding:15px 20px;display:flex;justify-content:space-between;align-items:center}
        .mu-plugins-title{font-size:18px;font-weight:600;margin:0}
        .mu-plugins-table{width:100%;border-collapse:collapse;margin:0}
        .mu-plugins-table th{background:#f1f1f1;border-bottom:1px solid #e5e5e5;padding:12px 15px;text-align:left}
        .mu-plugins-table td{padding:14px;border-bottom:1px solid #f0f0f1;vertical-align:middle}
        .plugin-name{font-weight:600;color:#2271b1}
        .plugin-path{color:#666;font-size:12px}
        .toggle-switch{position:relative;display:inline-block;width:50px;height:24px}
        .toggle-switch input{opacity:0;width:0;height:0}
        .toggle-slider{position:absolute;cursor:pointer;top:0;left:0;right:0;bottom:0;background:#ccc;transition:.3s;border-radius:24px}
        .toggle-slider:before{position:absolute;content:"";height:18px;width:18px;left:3px;bottom:3px;background:#fff;transition:.3s;border-radius:50%}
        input:checked + .toggle-slider{background:#0073aa}
        input:checked + .toggle-slider:before{transform:translateX(26px)}
        .notice-success{background:#d1e7dd;border-left:4px solid #198754;color:#0f5132;padding:12px;margin:16px 0}
        .config-card{background:#fff;border:1px solid #e5e5e5;border-radius:6px;padding:16px;margin-top:16px}
        </style>
        <?php
    }

    /* ===== Listado Single ===== */
    public function render_single_list() {
        if (!current_user_can('manage_options')) wp_die('No tienes permisos suficientes.');
        $plugins = $this->list_mu_php_files();

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && check_admin_referer('mu_pm_save_single')) {
            $new = isset($_POST['mu_plugins']) ? array_map('sanitize_text_field', (array) $_POST['mu_plugins']) : [];
            $this->save_single_active($new);
            echo '<div class="notice notice-success"><p>✓ Configuración guardada.</p></div>';
        }

        $active = $this->get_single_active();
        ?>
        <div class="wrap">
            <div class="mu-plugins-container">
                <div class="mu-plugins-header">
                    <h2 class="mu-plugins-title">📦 MU Plugins (Sitio)</h2>
                </div>
                <form method="post">
                    <?php wp_nonce_field('mu_pm_save_single'); ?>
                    <table class="mu-plugins-table">
                        <thead><tr><th style="width:60%;">Plugin</th><th style="width:20%;">Activo</th><th style="width:20%;">Acciones</th></tr></thead>
                        <tbody>
                        <?php foreach ($plugins as $file): ?>
                        <tr>
                            <td>
                                <div class="plugin-name"><?php echo esc_html(pathinfo($file, PATHINFO_FILENAME)); ?></div>
                                <div class="plugin-path"><?php echo esc_html($file); ?></div>
                            </td>
                            <td>
                                <label class="toggle-switch">
                                    <input type="checkbox" name="mu_plugins[]" value="<?php echo esc_attr($file); ?>" <?php checked(in_array($file, $active, true)); ?>>
                                    <span class="toggle-slider"></span>
                                </label>
                            </td>
                            <td>
                                <?php $cfg_url = admin_url('admin.php?page=mu-pm-config&plugin=' . rawurlencode($file)); ?>
                                <a class="button" href="<?php echo esc_url($cfg_url); ?>">Configurar</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot><tr><td colspan="3"><input type="submit" class="button button-primary" value="💾 Guardar cambios"></td></tr></tfoot>
                    </table>
                </form>
            </div>
        </div>
        <?php
    }

    /* ===== Listado Red ===== */
    public function render_network_list() {
        if (!current_user_can('manage_network_options')) wp_die('No tienes permisos suficientes.');
        $plugins = $this->list_mu_php_files();

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && check_admin_referer('mu_pm_save_network')) {
            $new = isset($_POST['mu_plugins']) ? array_map('sanitize_text_field', (array) $_POST['mu_plugins']) : [];
            $this->save_network_active($new);
            echo '<div class="notice notice-success"><p>✓ Configuración de red guardada.</p></div>';
        }

        $active = $this->get_network_active();
        ?>
        <div class="wrap">
            <div class="mu-plugins-container">
                <div class="mu-plugins-header">
                    <h2 class="mu-plugins-title">🌐 MU Plugins (Red)</h2>
                </div>
                <form method="post">
                    <?php wp_nonce_field('mu_pm_save_network'); ?>
                    <table class="mu-plugins-table">
                        <thead><tr><th style="width:60%;">Plugin</th><th style="width:20%;">Activo en Red</th><th style="width:20%;">Acciones</th></tr></thead>
                        <tbody>
                        <?php foreach ($plugins as $file): ?>
                        <tr>
                            <td>
                                <div class="plugin-name"><?php echo esc_html(pathinfo($file, PATHINFO_FILENAME)); ?></div>
                                <div class="plugin-path"><?php echo esc_html($file); ?></div>
                            </td>
                            <td>
                                <label class="toggle-switch">
                                    <input type="checkbox" name="mu_plugins[]" value="<?php echo esc_attr($file); ?>" <?php checked(in_array($file, $active, true)); ?>>
                                    <span class="toggle-slider"></span>
                                </label>
                            </td>
                            <td>
                                <?php $cfg_url = network_admin_url('admin.php?page=mu-pm-config&plugin=' . rawurlencode($file)); ?>
                                <a class="button" href="<?php echo esc_url($cfg_url); ?>">Configurar</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot><tr><td colspan="3"><input type="submit" class="button button-primary" value="💾 Guardar cambios (red)"></td></tr></tfoot>
                    </table>
                </form>
            </div>
        </div>
        <?php
    }

    /* ===== Configuración por plugin ===== */
    public function render_config_page() {
        $is_network = $this->is_network;
        if ($is_network && !current_user_can('manage_network_options')) wp_die('No tienes permisos suficientes.');
        if (!$is_network && !current_user_can('manage_options')) wp_die('No tienes permisos suficientes.');

        $plugin = isset($_GET['plugin']) ? sanitize_text_field(wp_unslash($_GET['plugin'])) : '';

        // Si no viene parámetro, lista plugins con botón Configurar
        if (empty($plugin)) {
            $plugins = $this->list_mu_php_files();
            echo '<div class="wrap"><h1>Configurar MU Plugin</h1>';
            if (empty($plugins)) {
                echo '<div class="config-card"><p>No se encontraron plugins en <code>mu-plugins/</code>.</p></div>';
            } else {
                echo '<div class="config-card"><p>Selecciona un plugin para configurar:</p><ul>';
                foreach ($plugins as $p) {
                    $url = ($is_network ? network_admin_url('admin.php?page=mu-pm-config&plugin=' . rawurlencode($p))
                                        : admin_url('admin.php?page=mu-pm-config&plugin=' . rawurlencode($p)));
                    echo '<li style="margin:.25rem 0;"><a class="button" href="'.esc_url($url).'">Configurar '.esc_html($p).'</a></li>';
                }
                echo '</ul></div>';
            }
            $back = $is_network ? network_admin_url('admin.php?page=mu-pm-network') : admin_url('admin.php?page=mu-pm-single');
            echo '<p><a class="button" href="'.esc_url($back).'">Volver</a></p></div>';
            return;
        }

        $base = pathinfo($plugin, PATHINFO_BASENAME);
        $slug = sanitize_title($base);
        $base_no_ext = strtolower(pathinfo($base, PATHINFO_FILENAME));

        echo '<div class="wrap"><h1>Configurar: '.esc_html($base).'</h1><div class="config-card">';

        // ===== Configuración específica por plugin =====
        // Soportar ambas grafías: ie-accessibility (correcto) e ie-accesibility (una sola 's')
        $ie_access_slugs = ['ie-accessibility', 'ie-accesibility'];

        if (in_array($base_no_ext, $ie_access_slugs, true)) {
            // IE - Accessibility
            $option_key_network = 'mu_setting_ie_accessibility_alt_blogs';   // array IDs sitios
            $option_key_single  = 'mu_setting_ie_accessibility_alt_enabled'; // bool

            if ($_SERVER['REQUEST_METHOD'] === 'POST' && check_admin_referer('mu_pm_save_config_'.$slug)) {
                if ($is_network) {
                    $posted = isset($_POST['alt_blogs']) ? array_map('intval', (array) $_POST['alt_blogs']) : [];
                    update_site_option($option_key_network, array_values(array_unique($posted)));
                    echo '<div class="notice notice-success"><p>✓ Configuración de red guardada.</p></div>';
                } else {
                    $enabled = !empty($_POST['alt_enabled']) ? 1 : 0;
                    update_option($option_key_single, $enabled ? 1 : 0);
                    echo '<div class="notice notice-success"><p>✓ Configuración del sitio guardada.</p></div>';
                }
            }

            echo '<form method="post">';
            wp_nonce_field('mu_pm_save_config_'.$slug);

            if ($is_network) {
                $sites = get_sites(['fields' => 'ids']);
                $selected = (array) get_site_option($option_key_network, []);
                echo '<p><strong>“ALT por defecto en imágenes”</strong> — habilitar solo en los siguientes sitios:</p>';
                echo '<select name="alt_blogs[]" multiple size="8" style="width:100%;max-width:560px">';
                foreach ($sites as $bid) {
                    $blogname = get_blog_option($bid, 'blogname', 'Sitio '.$bid);
                    $sel = in_array((int)$bid, array_map('intval', $selected), true) ? 'selected' : '';
                    echo '<option value="'.(int)$bid.'" '.$sel.'>'.esc_html($blogname.' (ID: '.$bid.')').'</option>';
                }
                echo '</select>';
                echo '<p style="margin-top:12px;"><button class="button button-primary">Guardar ajustes (red)</button></p>';

            } else {
                $enabled = (bool) get_option($option_key_single, false);
                echo '<label><input type="checkbox" name="alt_enabled" value="1" '.checked($enabled, true, false).'> Activar “ALT por defecto en imágenes” en este sitio</label>';
                echo '<p style="margin-top:12px;"><button class="button button-primary">Guardar ajustes</button></p>';
            }

            echo '</form>';

        } else {
            // Plugins sin configuración específica
            echo '<p>Este plugin no tiene opciones de configuración.</p>';
        }

        $back = $is_network ? network_admin_url('admin.php?page=mu-pm-network') : admin_url('admin.php?page=mu-pm-single');
        echo '<p><a class="button" href="'.esc_url($back).'">Volver</a></p>';
        echo '</div></div>';
    }
}

/* ===== Activación / Uninstall ===== */
function mu_pm_activate($network_wide) {
    if (is_multisite() && $network_wide) {
        if (get_site_option('mu_pm_network_active', null) === null) update_site_option('mu_pm_network_active', []);
    } else {
        if (get_option('mu_pm_active', null) === null) update_option('mu_pm_active', []);
    }
}
register_activation_hook(__FILE__, 'mu_pm_activate');

function mu_pm_uninstall() {
    if (is_multisite()) {
        delete_site_option('mu_pm_network_active');
    } else {
        delete_option('mu_pm_active');
    }
    // No borramos opciones específicas de plugins.
}
register_uninstall_hook(__FILE__, 'mu_pm_uninstall');

// Instancia temprana para exponer mu_pm_is_active lo antes posible
MU_Plugin_Manager::instance();

endif;
