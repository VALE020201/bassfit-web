<?php
/**
 * Plugin Name: Bassfit Headless Architecture & Business Rules
 * Description: Reglas de negocio obligatorias para el ecosistema Headless de Bassfit (WordPress + WooCommerce). Bloquea la compra directa de Suplementos (Venta Consultiva por WhatsApp), desactiva comentarios/fechas en el blog Evergreen SEO, gestiona el Libro de Reclamaciones Virtual (INDECOPI) en el panel de WordPress y sincroniza pedidos/catálogo.
 * Version: 2.0.0
 * Author: Arquitectura Full Stack - Bassfit Perú
 * Text Domain: bassfit-headless
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

if ( file_exists( plugin_dir_path( __FILE__ ) . 'bassfit-payments.php' ) ) {
    require_once plugin_dir_path( __FILE__ ) . 'bassfit-payments.php';
}

if ( ! class_exists( 'Bassfit_Headless_Engine' ) ) :

class Bassfit_Headless_Engine {

    /** @var Bassfit_Payments_Manager|null */
    private $payments_manager = null;

    /**
     * Slugs de categorías de WooCommerce sujetas a Venta Consultiva obligatoria (WhatsApp).
     */
    const CONSULTATIVE_CATEGORY_SLUGS = array( 'suplementos', 'cuidado-y-suplementos', 'nutricion', 'fajas-reductoras-consultiva' );

    public function __construct() {
        if ( class_exists( 'Bassfit_Payments_Manager' ) ) {
            $this->payments_manager = new Bassfit_Payments_Manager();
        }
        // 1. Restricción Estricta en Backend: Suplementos NO comprables directamente
        add_filter( 'woocommerce_is_purchasable', array( $this, 'restrict_supplements_purchasable' ), 99, 2 );
        add_filter( 'woocommerce_variation_is_purchasable', array( $this, 'restrict_supplements_purchasable' ), 99, 2 );
        add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'validate_add_to_cart_no_supplements' ), 99, 3 );
        add_action( 'woocommerce_check_cart_items', array( $this, 'purge_supplements_from_cart_on_checkout' ) );

        // 2. Protección en WooCommerce Store API / REST API contra inyección en carrito o pedidos
        add_filter( 'woocommerce_rest_pre_insert_shop_order_object', array( $this, 'block_supplements_in_rest_order' ), 10, 3 );
        add_filter( 'woocommerce_store_api_add_to_cart_data', array( $this, 'block_supplements_in_store_api' ), 10, 2 );

        // 3. Campos personalizados y Endpoints REST API (Libro de Reclamaciones, Checkout y Catálogo)
        add_action( 'rest_api_init', array( $this, 'register_headless_rest_fields' ) );
        add_action( 'rest_api_init', array( $this, 'register_bassfit_api_routes' ) );

        // 4. Interceptor directo para rutas /api/reclamaciones, /api/checkout, /api/catalog y Frontend Web
        add_action( 'init', array( $this, 'register_reclamaciones_cpt' ) );
        add_action( 'init', array( $this, 'register_noticias_sub_cpts' ), 10 );
        add_action( 'init', array( $this, 'maybe_seed_initial_noticias' ), 15 );
        add_action( 'init', array( $this, 'intercept_direct_api_paths' ), 20 );
        add_action( 'template_redirect', array( $this, 'serve_headless_frontend_app' ), 1 );

        // 5. Columnas, Simplificación de Productos, Menú Limpio y Español 100% en WordPress Admin
        add_filter( 'locale', array( $this, 'force_spanish_locale' ), 999 );
        add_filter( 'determine_locale', array( $this, 'force_spanish_locale' ), 999 );
        add_filter( 'gettext', array( $this, 'translate_admin_ui_to_spanish' ), 999, 3 );
        add_filter( 'ngettext', array( $this, 'translate_admin_ui_to_spanish' ), 999, 3 );
        add_action( 'admin_init', array( $this, 'ensure_spanish_language_packs' ) );
        add_filter( 'manage_bassfit_reclamo_posts_columns', array( $this, 'set_reclamo_columns' ) );
        add_action( 'manage_bassfit_reclamo_posts_custom_column', array( $this, 'render_reclamo_column' ), 10, 2 );
        add_action( 'add_meta_boxes', array( $this, 'register_reclamo_metabox' ), 99 );
        add_action( 'add_meta_boxes', array( $this, 'register_featured_product_metabox' ), 30 );
        add_action( 'add_meta_boxes', array( $this, 'register_noticias_sub_metaboxes' ), 30 );
        add_action( 'save_post', array( $this, 'save_video_metabox' ), 999 );
        add_action( 'save_post', array( $this, 'save_noticias_sub_metaboxes' ), 30 );
        add_action( 'save_post_bassfit_reclamo', array( $this, 'save_reclamo_response_metabox' ), 20 );
        add_action( 'manage_posts_extra_tablenav', array( $this, 'render_reclamaciones_export_button' ) );
        add_action( 'admin_post_bassfit_export_reclamaciones', array( $this, 'handle_export_reclamaciones_csv' ) );
        add_action( 'save_post_product', array( $this, 'save_featured_product_metabox' ), 20 );
        add_action( 'all_admin_notices', array( $this, 'render_noticias_top_tabs' ), 5 );
        add_action( 'post_submitbox_misc_actions', array( $this, 'render_draft_checkbox_in_publish_box' ), 5 );
        add_filter( 'wp_insert_post_data', array( $this, 'apply_draft_checkbox_status' ), 20, 2 );
        add_action( 'wp_ajax_bassfit_quick_save_product', array( $this, 'handle_ajax_quick_save_product' ) );
        add_action( 'admin_menu', array( $this, 'register_videos_admin_menu' ) );
        add_action( 'admin_menu', array( $this, 'simplify_wordpress_admin_menu' ), PHP_INT_MAX );
        add_action( 'admin_bar_menu', array( $this, 'clean_up_admin_bar' ), 9999 );
        add_action( 'wp_dashboard_setup', array( $this, 'setup_bassfit_dashboard' ), 9999 );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_media_uploader' ) );
        add_action( 'admin_head', array( $this, 'clean_up_product_admin_screen' ) );

        // 6. Normalización y Optimización Automática de Imágenes al Subir (Sin recortes ni errores de tamaño/formato)
        add_filter( 'upload_mimes', array( $this, 'allow_all_web_image_mimes' ) );
        add_filter( 'wp_check_filetype_and_ext', array( $this, 'fix_modern_image_filetype_check' ), 10, 4 );
        add_filter( 'big_image_size_threshold', '__return_false' );
        add_filter( 'wp_handle_upload', array( $this, 'auto_normalize_uploaded_image' ) );

        // 6. Formato Evergreen en Blog ("Noticias / Comunidad / Tribu") y Blindaje OWASP XML-RPC
        add_action( 'init', array( $this, 'disable_comments_globally' ) );
        add_filter( 'comments_open', '__return_false', 20, 2 );
        add_filter( 'pings_open', '__return_false', 20, 2 );
        add_filter( 'xmlrpc_enabled', '__return_false' );
        add_filter( 'wp_is_application_passwords_available', '__return_false', PHP_INT_MAX );
        add_filter( 'wp_is_application_passwords_available_for_user', '__return_false', PHP_INT_MAX );
        add_filter( 'authenticate', array( $this, 'check_wp_login_brute_force' ), 99, 3 );
        add_action( 'wp_login_failed', array( $this, 'record_wp_login_failure' ), 10, 2 );
        add_action( 'wp_login', array( $this, 'clear_wp_login_failures' ), 10, 2 );
        add_filter( 'wp_login_errors', array( $this, 'sanitize_wp_login_errors' ), 20, 2 );
        add_filter( 'rest_prepare_post', array( $this, 'sanitize_evergreen_post_rest_response' ), 10, 3 );
        add_action( 'init', array( $this, 'maybe_set_peru_timezone' ), 1 );
        add_filter( 'wp_sitemaps_add_provider', array( $this, 'disable_users_sitemap_provider' ), 10, 2 );
        add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'exclude_transactional_pages_from_sitemap' ), 10, 2 );
    }

    /**
     * Oculta el sitemap de usuarios (/wp-sitemap-users-1.xml) para evitar enumeración del usuario admin.
     */
    public function disable_users_sitemap_provider( $provider, $name ) {
        if ( 'users' === $name ) {
            return false;
        }
        return $provider;
    }

    /**
     * Excluye páginas transaccionales (Cart, Checkout, My Account) del sitemap XML de páginas.
     */
    public function exclude_transactional_pages_from_sitemap( $args, $post_type ) {
        if ( 'page' !== $post_type || ! function_exists( 'wc_get_page_id' ) ) {
            return $args;
        }
        $exclude = array_filter( array_map( 'absint', array(
            wc_get_page_id( 'shop' ),
            wc_get_page_id( 'cart' ),
            wc_get_page_id( 'checkout' ),
            wc_get_page_id( 'myaccount' ),
        ) ) );
        if ( ! empty( $exclude ) ) {
            $current = isset( $args['post__not_in'] ) && is_array( $args['post__not_in'] ) ? $args['post__not_in'] : array();
            $args['post__not_in'] = array_values( array_unique( array_merge( $current, $exclude ) ) );
        }
        return $args;
    }

    /**
     * Configura una sola vez la zona horaria oficial de Perú (America/Lima) en WordPress.
     */
    public function maybe_set_peru_timezone() {
        if ( get_option( 'bassfit_peru_tz_applied_v1' ) ) {
            return;
        }
        update_option( 'timezone_string', 'America/Lima' );
        update_option( 'gmt_offset', -5 );
        update_option( 'bassfit_peru_tz_applied_v1', 1 );
    }

    /**
     * Registra el tipo de contenido "Libro de Reclamaciones" en el menú de WordPress Admin.
     */
    public function maybe_seed_initial_noticias() {
        if ( get_option( 'bassfit_seeded_noticias_v1' ) ) {
            return;
        }
        $events = array(
            array( 'title' => 'Masterclass de Calistenia: Dominadas y Fondos en Barra 8en1', 'cat' => 'Entrenamientos especiales', 'mod' => 'Presencial', 'date' => 'Sábado, 15 de Noviembre 2026', 'time' => '09:00 AM - 11:30 AM', 'loc' => 'Parque Miguel de Cervantes (Av. del Ejército, San Isidro, Lima)', 'desc' => 'Entrenamiento grupal al aire libre para perfeccionar la técnica de tracción estricta, dominadas con agarre neutro, fondos en paralelas y progresiones con cinturón de lastre.', 'inst' => 'Coach Marco Antonio (Especialista en Calistenia Bassfit)', 'price' => 'Gratuito para Clientes Bassfit', 'img' => 'images/products/barras-8en1-multifuncional-1.jpg' ),
            array( 'title' => 'Taller Vivencial: Movilidad Articular & Descarga con Foam Roller', 'cat' => 'Eventos presenciales', 'mod' => 'Presencial', 'date' => 'Domingo, 23 de Noviembre 2026', 'time' => '08:30 AM - 10:00 AM', 'loc' => 'Parque María Reiche (Malecón de la Marina, Miraflores, Lima)', 'desc' => 'Sesión práctica frente al mar para descontracturar columna, mejorar dorsiflexión de tobillo y liberar tensión miofascial con foam roller y bandas elásticas abiertas.', 'inst' => 'Lic. Valeria Gómez (Fisioterapeuta & Movilidad BF)', 'price' => 'Ingreso Libre / Previa Inscripción', 'img' => 'images/products/foam-roller-1.jpg' ),
            array( 'title' => 'Stand Bassfit en Feria Deportiva & Expo Fitness Lima 2026', 'cat' => 'Stands y ferias', 'mod' => 'Presencial', 'date' => 'Sábado, 28 de Noviembre 2026', 'time' => '10:00 AM - 06:00 PM', 'loc' => 'Explanada del Parque de la Reserva (Cercado de Lima)', 'desc' => 'Ven a probar toda nuestra línea de implementos en vivo: mancuernas cromadas, barras multifunción, colchonetas y suplementos con descuentos exclusivos de feria y asesoría técnica directa.', 'inst' => 'Equipo Oficial Bassfit Perú', 'price' => 'Acceso Gratuito a la Feria', 'img' => 'images/mockup_vlog_hd.jpg' ),
            array( 'title' => 'Entrenamiento Funcional en Vivo & Técnica Biomecánica', 'cat' => 'Clases online', 'mod' => 'Online', 'date' => 'Jueves, 03 de Diciembre 2026', 'time' => '07:00 PM - 08:30 PM', 'loc' => 'Google Meet / YouTube Live Privado', 'desc' => 'Clase online en vivo guiada paso a paso: calentamiento dinámico, circuito de fuerza con bandas de resistencia y mancuernas, corrección de postura en tiempo real y ronda de preguntas.', 'inst' => 'Head Coach Bassfit & Staff Técnico', 'price' => '100% Online Gratuito', 'img' => 'images/products/bandas-elasticas-abiertas-1.jpg' ),
            array( 'title' => 'Desafío de Calistenia: Reto Comunitario de Tracción & Resistencia', 'cat' => 'Otros eventos', 'mod' => 'Presencial', 'date' => 'Sábado, 12 de Diciembre 2026', 'time' => '08:00 AM - 11:00 AM', 'loc' => 'Complejo Deportivo Manuel Bonilla (Malecón de la Marina, Miraflores)', 'desc' => 'Torneo amistoso por categorías (amateur y avanzado) de dominadas estrictas, fondos en paralelas y flexiones con cronómetro. ¡Premios en implementos oficiales Bassfit a los ganadores!', 'inst' => 'Jueces de Calistenia Bassfit Perú', 'price' => 'Inscripción Gratuita', 'img' => 'images/products/escalera-pliometrica-1.jpg' ),
        );
        foreach ( $events as $ev ) {
            $pid = wp_insert_post( array(
                'post_type'    => 'bassfit_actividad',
                'post_status'  => 'publish',
                'post_title'   => $ev['title'],
                'post_content' => $ev['desc'],
            ) );
            if ( $pid && ! is_wp_error( $pid ) ) {
                update_post_meta( $pid, '_bf_act_category', $ev['cat'] );
                update_post_meta( $pid, '_bf_act_modality', $ev['mod'] );
                update_post_meta( $pid, '_bf_act_date', $ev['date'] );
                update_post_meta( $pid, '_bf_act_time', $ev['time'] );
                update_post_meta( $pid, '_bf_act_location', $ev['loc'] );
                update_post_meta( $pid, '_bf_act_instructor', $ev['inst'] );
                update_post_meta( $pid, '_bf_act_price', $ev['price'] );
                update_post_meta( $pid, '_bf_act_image_fallback', $ev['img'] );
            }
        }

        $tutorials = array(
            array( 'title' => 'Biomecánica del Remo con Mancuerna & Fuerza Posterior', 'cat' => 'Fuerza & Levantamiento', 'dur' => '06:45 min', 'desc' => 'Aprende a fijar la cintura escapular, evitar tirones lumbares y activar al 100% el dorsal ancho con mancuernas.', 'img' => 'images/mockup_vlog_hd.jpg' ),
            array( 'title' => 'Dominadas Perfectas en Barra 8en1 & Lastre Progresivo', 'cat' => 'Calistenia & Peso Corporal', 'dur' => '08:20 min', 'desc' => 'Técnica de agarre prono y supino, activación escapular y cómo utilizar el cinturón de lastre con seguridad.', 'img' => 'images/products/barras-8en1-multifuncional-1.jpg' ),
            array( 'title' => 'Liberación Miofascial con Foam Roller & Mat de Yoga', 'cat' => 'Yoga & Recuperación', 'dur' => '05:30 min', 'desc' => 'Protocolo de descarga para cuádriceps, banda iliotibial y zona dorsal para recuperar movilidad y evitar contracturas.', 'img' => 'images/products/foam-roller-1.jpg' ),
            array( 'title' => 'Pliometría & Coordinación con Escalera de Velocidad', 'cat' => 'Funcional & Resistencia', 'dur' => '07:15 min', 'desc' => 'Circuitos de agilidad visomotora, apoyos unipodales y cambio de ritmo para mejorar tu rendimiento deportivo.', 'img' => 'images/products/escalera-pliometrica-1.jpg' ),
            array( 'title' => 'Vendaje Profesional de Muñecas & Trabajo de Reflejos', 'cat' => 'Boxeo & Combate', 'dur' => '04:50 min', 'desc' => 'Protege tus nudillos y fija la articulación de la muñeca antes de golpear el saco o entrenar con la pelota de reflejos.', 'img' => 'images/products/vendas-de-boxeo-1.jpg' ),
            array( 'title' => 'Optimización Térmica: Uso de Faja Cinturilla & Gel Lipo', 'cat' => 'Cuidado Corporal', 'dur' => '04:10 min', 'desc' => 'Aprende a aplicar el gel reductor termogénico y regular la compresión de la faja para sesiones cardiovasculares seguras.', 'img' => 'images/products/faja-cinturilla-avispa-1.jpg' ),
        );
        foreach ( $tutorials as $tut ) {
            $pid = wp_insert_post( array(
                'post_type'    => 'bassfit_aprende',
                'post_status'  => 'publish',
                'post_title'   => $tut['title'],
                'post_content' => $tut['desc'],
            ) );
            if ( $pid && ! is_wp_error( $pid ) ) {
                update_post_meta( $pid, '_bf_apr_category', $tut['cat'] );
                update_post_meta( $pid, '_bf_apr_duration', $tut['dur'] );
                update_post_meta( $pid, '_bf_apr_image_fallback', $tut['img'] );
            }
        }
        update_option( 'bassfit_seeded_noticias_v1', '1' );
    }

    public function register_noticias_sub_cpts() {
        register_post_type( 'bassfit_actividad', array(
            'labels' => array(
                'name'          => 'Actividades',
                'singular_name' => 'Actividad',
                'add_new'       => 'Nueva Actividad',
                'add_new_item'  => 'Agregar Nueva Actividad',
                'edit_item'     => 'Editar Actividad',
                'not_found'     => 'No hay actividades registradas.',
            ),
            'public'       => false,
            'show_ui'      => true,
            'show_in_menu' => false,
            'supports'     => array( 'title', 'editor', 'thumbnail' ),
        ) );

        register_post_type( 'bassfit_aprende', array(
            'labels' => array(
                'name'          => 'Aprende con nosotros',
                'singular_name' => 'Clase / Tutorial',
                'add_new'       => 'Nuevo Tutorial',
                'add_new_item'  => 'Agregar Nuevo Tutorial',
                'edit_item'     => 'Editar Tutorial',
                'not_found'     => 'No hay tutoriales registrados.',
            ),
            'public'       => false,
            'show_ui'      => true,
            'show_in_menu' => false,
            'supports'     => array( 'title', 'editor', 'thumbnail' ),
        ) );
    }

    public function render_noticias_top_tabs() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen ) {
            return;
        }
        $pt = $screen->post_type;
        if ( ! in_array( $pt, array( 'post', 'bassfit_actividad', 'bassfit_aprende' ), true ) ) {
            return;
        }
        $tabs = array(
            'post' => array(
                'label'   => '📰 Artículos y consejos',
                'listUrl' => admin_url( 'edit.php' ),
                'newUrl'  => admin_url( 'post-new.php' ),
                'newText' => '+ Nuevo Artículo',
            ),
            'bassfit_actividad' => array(
                'label'   => '📅 Actividades',
                'listUrl' => admin_url( 'edit.php?post_type=bassfit_actividad' ),
                'newUrl'  => admin_url( 'post-new.php?post_type=bassfit_actividad' ),
                'newText' => '+ Nueva Actividad',
            ),
            'bassfit_aprende' => array(
                'label'   => '🎓 Aprende con nosotros',
                'listUrl' => admin_url( 'edit.php?post_type=bassfit_aprende' ),
                'newUrl'  => admin_url( 'post-new.php?post_type=bassfit_aprende' ),
                'newText' => '+ Nuevo Tutorial',
            ),
        );
        $active = $tabs[ $pt ];
        ?>
        <div style="background:#fff;border:2px solid #cbd5e1;border-radius:12px;padding:14px 18px;margin:16px 20px 10px 0;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;">
            <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
                <?php foreach ( $tabs as $key => $t ) : $is_cur = ( $key === $pt ); ?>
                    <a href="<?php echo esc_url( $t['listUrl'] ); ?>" style="padding:9px 16px;border-radius:999px;font-weight:800;font-size:13px;text-decoration:none;border:2px solid <?php echo $is_cur ? '#ff5500' : '#e2e8f0'; ?>;background:<?php echo $is_cur ? '#ff5500' : '#f8fafc'; ?>;color:<?php echo $is_cur ? '#ffffff' : '#0f172a'; ?>;">
                        <?php echo esc_html( $t['label'] ); ?>
                    </a>
                <?php endforeach; ?>
            </div>
            <a href="<?php echo esc_url( $active['newUrl'] ); ?>" style="padding:9px 18px;border-radius:10px;background:#0f172a;color:#ffffff;font-weight:800;font-size:13px;text-decoration:none;">
                <?php echo esc_html( $active['newText'] ); ?>
            </a>
        </div>
        <?php
    }

    public function register_noticias_sub_metaboxes() {
        add_meta_box(
            'bassfit_actividad_details',
            '📅 Datos de la Actividad (Fecha, Hora, Lugar)',
            array( $this, 'render_actividad_metabox' ),
            'bassfit_actividad',
            'normal',
            'high'
        );
        add_meta_box(
            'bassfit_aprende_details',
            '🎓 Datos del Tutorial (Video, Categoría, Duración)',
            array( $this, 'render_aprende_metabox' ),
            'bassfit_aprende',
            'normal',
            'high'
        );
    }

    public function render_actividad_metabox( $post ) {
        wp_nonce_field( 'bassfit_save_noticias_sub', 'bassfit_noticias_sub_nonce' );
        $mod   = get_post_meta( $post->ID, '_bf_act_modality', true ) ?: 'Presencial';
        $cat   = get_post_meta( $post->ID, '_bf_act_category', true ) ?: 'Entrenamientos especiales';
        $date  = get_post_meta( $post->ID, '_bf_act_date', true );
        $date_iso = get_post_meta( $post->ID, '_bf_act_date_iso', true );
        $time  = get_post_meta( $post->ID, '_bf_act_time', true );
        $t_start = get_post_meta( $post->ID, '_bf_act_time_start', true );
        $t_end   = get_post_meta( $post->ID, '_bf_act_time_end', true );
        if ( empty( $t_start ) && ! empty( $time ) && strpos( $time, '-' ) !== false ) {
            $parts   = array_map( 'trim', explode( '-', $time, 2 ) );
            $t_start = $parts[0] ?? '10:00 AM';
            $t_end   = $parts[1] ?? '12:00 PM';
        }
        if ( empty( $t_start ) ) { $t_start = '10:00 AM'; }
        if ( empty( $t_end ) )   { $t_end   = '12:00 PM'; }

        $time_options = array();
        for ( $h = 6; $h <= 22; $h++ ) {
            foreach ( array( '00', '30' ) as $min ) {
                if ( 22 === $h && '30' === $min ) continue;
                $ampm = ( $h >= 12 ) ? 'PM' : 'AM';
                $h12  = $h % 12;
                if ( 0 === $h12 ) $h12 = 12;
                $time_options[] = sprintf( '%02d:%s %s', $h12, $min, $ampm );
            }
        }

        $loc   = get_post_meta( $post->ID, '_bf_act_location', true );
        $price = get_post_meta( $post->ID, '_bf_act_price', true ) ?: 'Gratuito para Clientes Bassfit';
        $inst  = get_post_meta( $post->ID, '_bf_act_instructor', true ) ?: 'Head Coach Bassfit';
        ?>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px;">
            <div>
                <label style="display:block;font-weight:800;margin-bottom:4px;">Modalidad:</label>
                <select name="bf_act_modality" style="width:100%;padding:8px;border-radius:8px;">
                    <option value="Presencial" <?php selected( $mod, 'Presencial' ); ?>>Presencial</option>
                    <option value="Online" <?php selected( $mod, 'Online' ); ?>>Online</option>
                </select>
            </div>
            <div>
                <label style="display:block;font-weight:800;margin-bottom:4px;">Categoría:</label>
                <input type="text" name="bf_act_category" value="<?php echo esc_attr( $cat ); ?>" style="width:100%;padding:8px;border-radius:8px;" placeholder="Ej. Masterclass, Feria, Clase en vivo" />
            </div>
            <div>
                <label style="display:block;font-weight:800;margin-bottom:4px;">📅 Fecha (escoge en el calendario):</label>
                <input type="date" name="bf_act_date_iso" value="<?php echo esc_attr( $date_iso ); ?>" style="width:100%;padding:8px;border-radius:8px;" />
                <?php if ( ! empty( $date ) ) : ?>
                    <small style="display:block;color:#64748b;margin-top:4px;">Se muestra como: <strong><?php echo esc_html( $date ); ?></strong></small>
                <?php endif; ?>
            </div>
            <div>
                <label style="display:block;font-weight:800;margin-bottom:4px;">⏰ Hora (Inicio y Fin):</label>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;">
                    <select name="bf_act_time_start" style="width:100%;padding:8px;border-radius:8px;">
                        <?php foreach ( $time_options as $opt ) : ?>
                            <option value="<?php echo esc_attr( $opt ); ?>" <?php selected( $t_start, $opt ); ?>><?php echo esc_html( $opt ); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="bf_act_time_end" style="width:100%;padding:8px;border-radius:8px;">
                        <?php foreach ( $time_options as $opt ) : ?>
                            <option value="<?php echo esc_attr( $opt ); ?>" <?php selected( $t_end, $opt ); ?>><?php echo esc_html( $opt ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div>
                <label style="display:block;font-weight:800;margin-bottom:4px;">Lugar / Distrito (o enlace):</label>
                <input type="text" name="bf_act_location" value="<?php echo esc_attr( $loc ); ?>" style="width:100%;padding:8px;border-radius:8px;" placeholder="Ej. Parque Kennedy, Miraflores / Zoom" />
            </div>
            <div>
                <label style="display:block;font-weight:800;margin-bottom:4px;">Precio / Entrada:</label>
                <input type="text" name="bf_act_price" value="<?php echo esc_attr( $price ); ?>" style="width:100%;padding:8px;border-radius:8px;" />
            </div>
            <div>
                <label style="display:block;font-weight:800;margin-bottom:4px;">Coach / Instructor:</label>
                <input type="text" name="bf_act_instructor" value="<?php echo esc_attr( $inst ); ?>" style="width:100%;padding:8px;border-radius:8px;" />
            </div>
        </div>
        <?php
    }

    public function render_aprende_metabox( $post ) {
        wp_nonce_field( 'bassfit_save_noticias_sub', 'bassfit_noticias_sub_nonce' );
        $cat = get_post_meta( $post->ID, '_bf_apr_category', true ) ?: 'Fuerza & Levantamiento';
        $dur = get_post_meta( $post->ID, '_bf_apr_duration', true ) ?: '05:00 min';
        $vid = get_post_meta( $post->ID, '_bf_apr_video_url', true );
        ?>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px;">
            <div>
                <label style="display:block;font-weight:800;margin-bottom:4px;">Categoría:</label>
                <input type="text" name="bf_apr_category" value="<?php echo esc_attr( $cat ); ?>" style="width:100%;padding:8px;border-radius:8px;" />
            </div>
            <div>
                <label style="display:block;font-weight:800;margin-bottom:4px;">Duración:</label>
                <input type="text" name="bf_apr_duration" value="<?php echo esc_attr( $dur ); ?>" style="width:100%;padding:8px;border-radius:8px;" placeholder="Ej. 06:30 min" />
            </div>
            <div style="grid-column:1/-1;">
                <label style="display:block;font-weight:800;margin-bottom:4px;">Link del Video (YouTube o archivo .mp4):</label>
                <input type="url" name="bf_apr_video_url" value="<?php echo esc_attr( $vid ); ?>" style="width:100%;padding:8px;border-radius:8px;" placeholder="https://www.youtube.com/watch?v=..." />
            </div>
        </div>
        <?php
    }

    public function save_noticias_sub_metaboxes( $post_id ) {
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
            return;
        }
        if ( empty( $_POST['bassfit_noticias_sub_nonce'] ) || ! wp_verify_nonce( $_POST['bassfit_noticias_sub_nonce'], 'bassfit_save_noticias_sub' ) ) {
            return;
        }
        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            return;
        }
        $pt = get_post_type( $post_id );
        if ( 'bassfit_actividad' === $pt ) {
            update_post_meta( $post_id, '_bf_act_modality', sanitize_text_field( $_POST['bf_act_modality'] ?? 'Presencial' ) );
            update_post_meta( $post_id, '_bf_act_category', sanitize_text_field( $_POST['bf_act_category'] ?? '' ) );

            $date_iso = sanitize_text_field( $_POST['bf_act_date_iso'] ?? '' );
            if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date_iso, $dm ) ) {
                $ts     = mktime( 12, 0, 0, (int) $dm[2], (int) $dm[3], (int) $dm[1] );
                $days   = array( 'Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado' );
                $months = array( 1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril', 5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto', 9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre' );
                $w      = (int) gmdate( 'w', $ts );
                $m_num  = (int) $dm[2];
                $formatted_date = sprintf( '%s, %d de %s %s', $days[ $w ] ?? '', (int) $dm[3], $months[ $m_num ] ?? '', $dm[1] );
                update_post_meta( $post_id, '_bf_act_date_iso', $date_iso );
                update_post_meta( $post_id, '_bf_act_date', $formatted_date );
            }

            $t_start = sanitize_text_field( $_POST['bf_act_time_start'] ?? '' );
            $t_end   = sanitize_text_field( $_POST['bf_act_time_end'] ?? '' );
            if ( '' !== $t_start && '' !== $t_end ) {
                update_post_meta( $post_id, '_bf_act_time_start', $t_start );
                update_post_meta( $post_id, '_bf_act_time_end', $t_end );
                update_post_meta( $post_id, '_bf_act_time', $t_start . ' - ' . $t_end );
            }

            update_post_meta( $post_id, '_bf_act_location', sanitize_text_field( $_POST['bf_act_location'] ?? '' ) );
            update_post_meta( $post_id, '_bf_act_price', sanitize_text_field( $_POST['bf_act_price'] ?? '' ) );
            update_post_meta( $post_id, '_bf_act_instructor', sanitize_text_field( $_POST['bf_act_instructor'] ?? '' ) );
        } elseif ( 'bassfit_aprende' === $pt ) {
            update_post_meta( $post_id, '_bf_apr_category', sanitize_text_field( $_POST['bf_apr_category'] ?? '' ) );
            update_post_meta( $post_id, '_bf_apr_duration', sanitize_text_field( $_POST['bf_apr_duration'] ?? '' ) );
            update_post_meta( $post_id, '_bf_apr_video_url', esc_url_raw( $_POST['bf_apr_video_url'] ?? '' ) );
        }
    }

    public function register_reclamaciones_cpt() {
        register_post_type( 'bassfit_reclamo', array(
            'labels' => array(
                'name'               => 'Libro de Reclamaciones',
                'singular_name'      => 'Hoja de Reclamación',
                'menu_name'          => 'Libro de Reclamaciones',
                'all_items'          => 'Todas las Reclamaciones',
                'view_item'          => 'Ver Hoja de Reclamación',
                'search_items'       => 'Buscar por Código o DNI',
                'not_found'          => 'No hay reclamaciones registradas.',
            ),
            'public'              => false,
            'show_ui'             => true,
            'show_in_menu'        => true,
            'menu_position'       => 26,
            'menu_icon'           => 'dashicons-book-alt',
            'supports'            => array( 'title' ),
            'capability_type'     => 'post',
            'capabilities'        => array( 'create_posts' => 'do_not_allow' ),
            'map_meta_cap'        => true,
        ) );
    }

    public function set_reclamo_columns( $columns ) {
        return array(
            'cb'          => '<input type="checkbox" />',
            'title'       => 'Código Oficial',
            'consumidor'  => 'Consumidor / DNI',
            'contacto'    => 'Teléfono / Email',
            'naturaleza'  => 'Tipo / Bien',
            'estado_ind'  => 'Estado Legal (15 días háb.)',
            'date'        => 'Fecha de Registro',
        );
    }

    public function render_reclamo_column( $column, $post_id ) {
        switch ( $column ) {
            case 'consumidor':
                echo '<strong>' . esc_html( get_post_meta( $post_id, '_reclamo_nombre', true ) ) . '</strong><br>';
                echo '<small>' . esc_html( get_post_meta( $post_id, '_reclamo_tipo_doc', true ) . ': ' . get_post_meta( $post_id, '_reclamo_num_doc', true ) ) . '</small>';
                break;
            case 'contacto':
                echo esc_html( get_post_meta( $post_id, '_reclamo_telefono', true ) ) . '<br>';
                echo '<a href="mailto:' . esc_attr( get_post_meta( $post_id, '_reclamo_email', true ) ) . '">' . esc_html( get_post_meta( $post_id, '_reclamo_email', true ) ) . '</a>';
                break;
            case 'naturaleza':
                $tipo = strtoupper( (string) get_post_meta( $post_id, '_reclamo_tipo_reclamo', true ) );
                $bien = strtoupper( (string) get_post_meta( $post_id, '_reclamo_tipo_bien', true ) );
                $monto = get_post_meta( $post_id, '_reclamo_monto', true );
                echo '<strong>' . esc_html( $tipo ) . '</strong> (' . esc_html( $bien ) . ')';
                if ( $monto ) {
                    echo '<br><small>Monto: S/ ' . esc_html( $monto ) . '</small>';
                }
                break;
            case 'estado_ind':
                $estado = get_post_meta( $post_id, '_reclamo_estado', true ) ?: 'PENDIENTE DE RESPUESTA';
                echo '<span style="background:#fff7ed;color:#c2410c;padding:3px 8px;border-radius:12px;font-weight:bold;font-size:11px;border:1px solid #fed7aa;">' . esc_html( $estado ) . '</span>';
                break;
        }
    }

    public function enqueue_admin_media_uploader( $hook = '' ) {
        if ( is_admin() && in_array( $hook, array( 'toplevel_page_bassfit-videos-web', 'toplevel_page_bassfit-pasarela' ), true ) ) {
            wp_enqueue_media();
        }
    }

    /**
     * Fuerza el idioma Español (es_ES) en todo el panel de administración de WordPress y WooCommerce.
     */
    public function force_spanish_locale( $locale ) {
        return 'es_ES';
    }

    /**
     * Descarga e instala automáticamente los paquetes de idioma oficial en español (es_ES)
     * para WordPress y limpia preferencias de idioma en inglés del perfil de usuario.
     */
    public function ensure_spanish_language_packs() {
        if ( get_option( 'WPLANG' ) !== 'es_ES' ) {
            update_option( 'WPLANG', 'es_ES' );
        }
        $uid = get_current_user_id();
        if ( $uid && get_user_meta( $uid, 'locale', true ) !== '' ) {
            update_user_meta( $uid, 'locale', '' );
        }
        if ( ! get_option( 'bassfit_spanish_pack_installed_v2' ) ) {
            update_option( 'bassfit_spanish_pack_installed_v2', '1' );
            if ( ! function_exists( 'wp_download_language_pack' ) && file_exists( ABSPATH . 'wp-admin/includes/translation-install.php' ) ) {
                require_once ABSPATH . 'wp-admin/includes/translation-install.php';
            }
            if ( function_exists( 'wp_download_language_pack' ) ) {
                @wp_download_language_pack( 'es_ES' );
            }
        }
    }

    /**
     * Traduce al español cualquier texto o botón de WordPress/WooCommerce que aparezca en inglés.
     */
    public function translate_admin_ui_to_spanish( $translated, $text, $domain = 'default' ) {
        if ( ! is_admin() ) {
            return $translated;
        }
        static $dict = array(
            'Dashboard'                     => 'Panel Bassfit',
            'Home'                          => 'Inicio',
            'Posts'                         => 'Artículos / Noticias',
            'All Posts'                     => 'Todos los Artículos',
            'Add New Post'                  => 'Escribir Nuevo Artículo',
            'Edit Post'                     => 'Editar Artículo',
            'New Post'                      => 'Nuevo Artículo',
            'View Post'                     => 'Ver Artículo',
            'Search Posts'                  => 'Buscar Artículos',
            'No posts found.'               => 'No se encontraron artículos.',
            'Add New'                       => '➕ Añadir Nuevo',
            'Add new'                       => '➕ Añadir nuevo',
            'Add New Product'               => '➕ Añadir Nuevo Producto',
            'Add new product'               => '➕ Añadir nuevo producto',
            'Edit Product'                  => 'Editar Producto',
            'Edit product'                  => 'Editar producto',
            'Products'                      => 'Productos (Tienda)',
            'All Products'                  => 'Todos los Productos',
            'Search Products'               => 'Buscar productos',
            'Search products'               => 'Buscar productos',
            'Product'                       => 'Producto',
            'Product name'                  => 'Nombre del Producto',
            'Product description'           => 'Descripción Completa del Producto',
            'Product short description'     => 'Descripción Corta del Producto',
            'Product image'                 => 'Foto Principal del Producto',
            'Set product image'             => 'Subir / Elegir Foto del Producto',
            'Remove product image'          => 'Quitar foto del producto',
            'Product gallery'               => 'Galería de Fotos Adicionales',
            'Add product gallery images'    => 'Añadir más fotos a la galería',
            'Product categories'            => 'Categoría del Producto',
            'All Product Categories'        => 'Todas las Categorías',
            'Add new category'              => 'Añadir nueva categoría',
            'Product data'                  => 'Datos internos de WooCommerce (Opcional)',
            'Simple product'                => 'Producto simple',
            'Regular price'                 => 'Precio normal',
            'Sale price'                    => 'Precio de oferta',
            'Inventory'                     => 'Inventario / Stock',
            'Stock quantity'                => 'Cantidad en stock',
            'Stock status'                  => 'Estado del stock',
            'In stock'                      => 'En stock',
            'Out of stock'                  => 'Agotado',
            'On backorder'                  => 'Con reserva',
            'Categories'                    => 'Categorías',
            'Tags'                          => 'Etiquetas',
            'Media'                         => 'Fotos y Archivos',
            'Library'                       => 'Biblioteca Multimedia',
            'Add New Media File'            => 'Subir Nuevo Archivo',
            'Orders'                        => 'Pedidos de Clientes',
            'Order'                         => 'Pedido',
            'Publish'                       => 'Publicar / Guardar',
            'Update'                        => 'Actualizar / Guardar',
            'Save Draft'                    => 'Guardar Borrador',
            'Preview'                       => 'Vista Previa',
            'Move to Trash'                 => 'Mover a la Papelera',
            'Trash'                         => 'Papelera',
            'Published'                     => 'Publicado',
            'Draft'                         => 'Borrador',
            'All'                           => 'Todos',
            'Edit'                          => 'Editar',
            'Quick Edit'                    => 'Edición Rápida',
            'View'                          => 'Ver',
            'Title'                         => 'Título / Nombre',
            'Author'                        => 'Autor',
            'Date'                          => 'Fecha',
            'Price'                         => 'Precio',
            'Stock'                         => 'Stock',
            'SKU'                           => 'Código SKU',
            'Featured'                      => 'Destacado',
            'Featured image'                => 'Imagen Principal',
            'Set featured image'            => 'Subir / Elegir Imagen Principal',
            'Remove featured image'         => 'Quitar imagen principal',
            'Excerpt'                       => 'Resumen Corto del Artículo',
            'Add title'                     => 'Escribe aquí el título...',
            'Type / to choose a block'      => 'Escribe aquí el contenido completo de tu artículo...',
            'Filter by category'            => 'Filtrar por categoría',
            'Filter by product type'        => 'Filtrar por tipo',
            'Filter by stock status'        => 'Filtrar por stock',
            'Filter'                        => 'Filtrar',
            'Bulk actions'                  => 'Acciones en lote',
            'Apply'                         => 'Aplicar',
            'Screen Options'                => 'Opciones de pantalla',
            'Help'                          => 'Ayuda',
            'Howdy, %s'                     => 'Hola, %s',
            'Log Out'                       => 'Cerrar Sesión',
            'Edit Profile'                  => 'Editar Perfil',
            'Visit Site'                    => 'Ver Página Web Bassfit',
            'Visit Store'                   => 'Ver Tienda Bassfit',
        );
        if ( isset( $dict[ $text ] ) ) {
            return $dict[ $text ];
        }
        if ( isset( $dict[ $translated ] ) ) {
            return $dict[ $translated ];
        }
        return $translated;
    }

    /**
     * Limpia el menú lateral negro de WordPress para dejar SOLO las opciones esenciales de Bassfit en español.
     */
    public function simplify_wordpress_admin_menu() {
        global $menu, $submenu;

        // Si el desarrollador entra con ?modo_avanzado=1 puede ver todo el sistema completo
        if ( isset( $_GET['modo_avanzado'] ) ) {
            return;
        }

        // 1. Ocultar menús técnicos que confunden al dueño
        $menus_to_hide = array(
            'upload.php',                        // Fotos y Archivos
            'edit-comments.php',                 // Comentarios
            'edit.php?post_type=page',           // Páginas
            'themes.php',                        // Apariencia
            'plugins.php',                       // Plugins
            'users.php',                         // Usuarios
            'tools.php',                         // Herramientas
            'options-general.php',               // Ajustes
            'woocommerce-marketing',             // Marketing
            'wc-admin&path=/analytics/overview', // Análisis
            'wc-admin&path=/payments',           // Pagos
            'hostinger',                         // Hostinger
            'litespeed',                         // LiteSpeed Cache
            'wpforms-overview',                  // WPForms
        );
        // Permitir que el menú de inventario esté siempre visible
        foreach ( $menus_to_hide as $slug ) {
            remove_menu_page( $slug );
        }

        // También ocultar cualquier menú extra de marketing/análisis/pagos por coincidencia parcial
        if ( is_array( $menu ) ) {
            foreach ( $menu as $k => $item ) {
                $slug  = isset( $item[2] ) ? (string) $item[2] : '';
                $title = isset( $item[0] ) ? strtolower( trim( wp_strip_all_tags( (string) $item[0] ) ) ) : '';
                if ( 'bassfit-pasarela' === $slug ) {
                    continue;
                }
                if (
                    'pagos' === $title ||
                    'payments' === $title ||
                    false !== strpos( $slug, 'analytics' ) ||
                    false !== strpos( $slug, 'marketing' ) ||
                    false !== strpos( $slug, 'payments' ) ||
                    false !== strpos( $slug, 'hostinger' ) ||
                    false !== strpos( $slug, 'litespeed' ) ||
                    false !== strpos( $slug, 'omnisend' ) ||
                    false !== strpos( $slug, 'monsterinsights' )
                ) {
                    unset( $menu[ $k ] );
                }
            }
        }
        if ( is_array( $submenu ) ) {
            foreach ( $submenu as $parent => $items ) {
                if ( ! is_array( $items ) ) {
                    continue;
                }
                foreach ( $items as $sk => $sitem ) {
                    $sslug  = isset( $sitem[2] ) ? (string) $sitem[2] : '';
                    $stitle = isset( $sitem[0] ) ? strtolower( trim( wp_strip_all_tags( (string) $sitem[0] ) ) ) : '';
                    if ( 'bassfit-pasarela' === $sslug ) {
                        continue;
                    }
                    if (
                        'pagos' === $stitle ||
                        'payments' === $stitle ||
                        false !== strpos( $sslug, 'payments' ) ||
                        false !== strpos( $sslug, 'tab=checkout' ) ||
                        false !== strpos( $sslug, 'marketing' ) ||
                        false !== strpos( $sslug, 'analytics' )
                    ) {
                        unset( $submenu[ $parent ][ $sk ] );
                    }
                }
            }
        }

        // 2. Limpiar submenús innecesarios de Productos, Artículos y WooCommerce
        remove_submenu_page( 'edit.php?post_type=product', 'edit-tags.php?taxonomy=product_tag&amp;post_type=product' );
        remove_submenu_page( 'edit.php?post_type=product', 'edit-tags.php?taxonomy=product_brand&amp;post_type=product' );
        remove_submenu_page( 'edit.php?post_type=product', 'product_attributes' );
        remove_submenu_page( 'edit.php?post_type=product', 'product-reviews' );
        remove_submenu_page( 'edit.php', 'edit-tags.php?taxonomy=post_tag' );

        if ( isset( $submenu['woocommerce'] ) && is_array( $submenu['woocommerce'] ) ) {
            foreach ( $submenu['woocommerce'] as $sk => $sitem ) {
                $sslug = isset( $sitem[2] ) ? (string) $sitem[2] : '';
                if ( false === strpos( $sslug, 'wc-orders' ) && false === strpos( $sslug, 'shop_order' ) ) {
                    unset( $submenu['woocommerce'][ $sk ] );
                } else {
                    $submenu['woocommerce'][ $sk ][0] = 'Ver Todos los Pedidos';
                }
            }
        }

        // 3. Renombrar todos los menús visibles al español claro y directo
        if ( is_array( $menu ) ) {
            foreach ( $menu as $k => $item ) {
                $slug = isset( $item[2] ) ? (string) $item[2] : '';
                if ( 'index.php' === $slug ) {
                    $menu[ $k ][0] = '🏠 Inicio Bassfit';
                } elseif ( 'edit.php?post_type=product' === $slug ) {
                    $menu[ $k ][0] = '📦 Productos (Tienda)';
                } elseif ( 'woocommerce' === $slug ) {
                    $menu[ $k ][0] = '🛒 Pedidos Recibidos';
                } elseif ( 'edit.php' === $slug ) {
                    $menu[ $k ][0] = '📝 Artículos / Noticias';
                } elseif ( 'edit.php?post_type=bassfit_reclamo' === $slug ) {
                    $menu[ $k ][0] = '📖 Reclamaciones';
                } elseif ( 'upload.php' === $slug ) {
                    $menu[ $k ][0] = '🖼️ Fotos y Archivos';
                }
            }
        }

        // Renombrar submenús de Productos
        if ( isset( $submenu['edit.php?post_type=product'] ) && is_array( $submenu['edit.php?post_type=product'] ) ) {
            foreach ( $submenu['edit.php?post_type=product'] as $sk => $sitem ) {
                $sslug = isset( $sitem[2] ) ? (string) $sitem[2] : '';
                if ( 'edit.php?post_type=product' === $sslug ) {
                    $submenu['edit.php?post_type=product'][ $sk ][0] = 'Todos los Productos';
                } elseif ( 'post-new.php?post_type=product' === $sslug ) {
                    $submenu['edit.php?post_type=product'][ $sk ][0] = '➕ Añadir Producto';
                } elseif ( false !== strpos( $sslug, 'product_cat' ) ) {
                    $submenu['edit.php?post_type=product'][ $sk ][0] = 'Categorías';
                }
            }
        }

        // Renombrar submenús de Artículos / Noticias
        if ( isset( $submenu['edit.php'] ) && is_array( $submenu['edit.php'] ) ) {
            foreach ( $submenu['edit.php'] as $sk => $sitem ) {
                $sslug = isset( $sitem[2] ) ? (string) $sitem[2] : '';
                if ( 'edit.php' === $sslug ) {
                    $submenu['edit.php'][ $sk ][0] = 'Todos los Artículos';
                } elseif ( 'post-new.php' === $sslug ) {
                    $submenu['edit.php'][ $sk ][0] = '➕ Escribir Artículo';
                } elseif ( false !== strpos( $sslug, 'category' ) ) {
                    $submenu['edit.php'][ $sk ][0] = 'Categorías';
                }
            }
        }

        // Limpiar submenú de Inicio (quitar Updates)
        remove_submenu_page( 'index.php', 'update-core.php' );
    }

    /**
     * Limpia inmediatamente el caché de Hostinger CDN (hcdn) y LiteSpeed Web Server
     * para que https://bassfitperu.com/ nunca muestre versiones antiguas en caché.
     */
    public function purge_hostinger_and_litespeed_cache() {
        if ( ! headers_sent() ) {
            header( 'X-LiteSpeed-Purge: *' );
        }
        if ( has_action( 'litespeed_purge_all' ) ) {
            do_action( 'litespeed_purge_all' );
        }
        delete_transient( 'hostinger_cdn_purge_throttle' );
        if ( has_action( 'litespeed_purged_all' ) ) {
            do_action( 'litespeed_purged_all' );
        }
        if ( class_exists( '\Hostinger\Cdn\CachePurger' ) && class_exists( '\Hostinger\Cdn\CacheClient' ) && class_exists( '\Hostinger\Cdn\SoftwareIdResolver' ) && class_exists( '\Hostinger\WpHelper\Utils' ) ) {
            try {
                $utils    = new \Hostinger\WpHelper\Utils();
                $client   = new \Hostinger\Cdn\CacheClient( $utils );
                $resolver = new \Hostinger\Cdn\SoftwareIdResolver( $utils );
                $purger   = new \Hostinger\Cdn\CachePurger( $client, $resolver, $utils );
                $purger->purge_all();
                $purger->purge_cdn();
            } catch ( \Throwable $e ) {
                // Ignore if CDN API unavailable
            }
        }
    }

    /**
     * Sirve siempre la aplicación web oficial de Bassfit Perú (index.html) en el frontend,
     * evitando que WordPress muestre el tema por defecto ("Hello world!") cuando el dueño
     * hace clic en "Ver Página Web Bassfit Perú", "Ver Tienda" o "Ver Producto".
     */
    public function serve_headless_frontend_app() {
        if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
            return;
        }

        $uri      = (string) parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/', PHP_URL_PATH );
        $norm_uri = '/' . trim( $uri, '/' );

        // Permitir robots.txt y sitemaps XML nativos de WordPress para SEO/rastreadores.
        if ( is_robots() || '/robots.txt' === $norm_uri ) {
            return;
        }
        if ( '/sitemap.xml' === $norm_uri || '/sitemap_index.xml' === $norm_uri ) {
            wp_safe_redirect( home_url( '/wp-sitemap.xml' ), 301 );
            exit;
        }
        if ( preg_match( '#^/wp-sitemap.*\.xml$#i', $norm_uri ) || get_query_var( 'sitemap' ) || get_query_var( 'sitemap-stylesheet' ) ) {
            return;
        }

        // Rutas válidas del frontend SPA que deben cargar index.html aunque no correspondan a un post de WP.
        $spa_routes = array( '/', '/index.php', '/index.html', '/tienda', '/asesorias', '/vlogs', '/actividades', '/aprende', '/contacto', '/reclamaciones' );
        if ( is_404() && ! in_array( strtolower( $norm_uri ), $spa_routes, true ) ) {
            status_header( 404 );
            nocache_headers();
            header( 'Content-Type: text/html; charset=UTF-8' );
            echo '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"><meta name="robots" content="noindex"><title>Página no encontrada (404) | BASSFIT Perú</title></head><body style="font-family:system-ui,sans-serif;background:#0f172a;color:#f8fafc;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:24px;text-align:center;"><div style="max-width:460px;background:#1e293b;border:1px solid #334155;border-radius:16px;padding:32px;"><h1 style="margin:0 0 12px 0;font-size:24px;">Página no encontrada (404)</h1><p style="color:#cbd5e1;font-size:14px;line-height:1.5;margin:0 0 20px 0;">La dirección que buscas no existe o fue movida en Bassfit Perú.</p><a href="' . esc_url( home_url( '/' ) ) . '" style="display:inline-block;background:#ff5500;color:#fff;text-decoration:none;font-weight:700;padding:12px 20px;border-radius:10px;font-size:14px;">Ir al inicio de Bassfit Perú</a></div></body></html>';
            exit;
        }

        $html_file = ABSPATH . 'index.html';
        if ( ! file_exists( $html_file ) ) {
            $html_file = ABSPATH . 'bassfit.html';
        }
        if ( file_exists( $html_file ) ) {
            status_header( 200 );
            header( 'Content-Type: text/html; charset=UTF-8' );

            $norm_lower = untrailingslashit( strtolower( $norm_uri ) );
            $is_transactional = in_array( $norm_lower, array( '/cart', '/checkout', '/my-account', '/carrito', '/finalizar-compra', '/mi-cuenta' ), true )
                || ( function_exists( 'is_cart' ) && is_cart() )
                || ( function_exists( 'is_checkout' ) && is_checkout() )
                || ( function_exists( 'is_account_page' ) && is_account_page() );

            if ( $is_transactional ) {
                nocache_headers();
                header( 'X-Robots-Tag: noindex, nofollow' );
                header( 'X-LiteSpeed-Cache-Control: no-cache' );
            }

            $html = file_get_contents( $html_file );
            if ( ! is_string( $html ) || '' === $html ) {
                readfile( $html_file );
                exit;
            }

            $ssr_title = '';
            $ssr_desc  = '';
            $ssr_canon = '';
            $ssr_img   = '';
            $ssr_ld    = '';
            $ssr_root  = '';

            if ( $is_transactional ) {
                $html = str_ireplace( '</head>', "<meta name=\"robots\" content=\"noindex, nofollow\" />\n</head>", $html );
            } elseif ( function_exists( 'is_product' ) && is_product() ) {
                $pid = get_queried_object_id();
                $product = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
                if ( $product ) {
                    $pname = wp_strip_all_tags( $product->get_name() );
                    $pdesc = wp_strip_all_tags( $product->get_short_description() ? $product->get_short_description() : $product->get_description() );
                    $pdesc = $pdesc ? mb_substr( preg_replace( '/\s+/', ' ', trim( $pdesc ) ), 0, 158 ) : 'Compra ' . $pname . ' en BASSFIT Perú con envíos a todo el Perú.';
                    $purl  = get_permalink( $pid );
                    $pimg  = $product->get_image_id() ? wp_get_attachment_image_url( $product->get_image_id(), 'large' ) : 'https://bassfitperu.com/images/brand/og-bassfit.jpg?v=1';
                    $pprice = number_format( (float) $product->get_price(), 2, '.', '' );
                    $psku   = (string) $product->get_sku();
                    $avail  = $product->is_in_stock() ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock';

                    $ssr_title = $pname . ' | BASSFIT Perú';
                    $ssr_desc  = $pdesc;
                    $ssr_canon = $purl;
                    $ssr_img   = $pimg ?: 'https://bassfitperu.com/images/brand/og-bassfit.jpg?v=1';
                    $ld_obj    = array(
                        '@context'    => 'https://schema.org',
                        '@type'       => 'Product',
                        'name'        => $pname,
                        'image'       => array( $ssr_img ),
                        'description' => $pdesc,
                        'sku'         => $psku ? $psku : (string) $pid,
                        'brand'       => array( '@type' => 'Brand', 'name' => 'BASSFIT Perú' ),
                        'offers'      => array(
                            '@type'         => 'Offer',
                            'url'           => $purl,
                            'priceCurrency' => 'PEN',
                            'price'         => $pprice,
                            'availability'  => $avail,
                            'itemCondition' => 'https://schema.org/NewCondition',
                        ),
                    );
                    $ssr_ld   = '<script type="application/ld+json">' . wp_json_encode( $ld_obj, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . '</script>';
                    $ssr_root = '<main style="max-width:960px;margin:0 auto;padding:24px;font-family:system-ui,sans-serif"><h1>' . esc_html( $pname ) . '</h1><p>' . esc_html( $pdesc ) . '</p><p>Precio: S/ ' . esc_html( $pprice ) . '</p></main>';
                }
            } elseif ( function_exists( 'is_tax' ) && is_tax( 'product_cat' ) ) {
                $term = get_queried_object();
                if ( $term && ! is_wp_error( $term ) ) {
                    $cname     = html_entity_decode( (string) $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
                    $cdesc     = $term->description ? wp_strip_all_tags( $term->description ) : 'Explora implementos de ' . $cname . ' en BASSFIT Perú.';
                    $curl      = get_term_link( $term );
                    $ssr_title = $cname . ' | Catálogo BASSFIT Perú';
                    $ssr_desc  = mb_substr( preg_replace( '/\s+/', ' ', trim( $cdesc ) ), 0, 158 );
                    $ssr_canon = is_string( $curl ) ? $curl : 'https://bassfitperu.com/';
                    $ssr_root  = '<main style="max-width:960px;margin:0 auto;padding:24px;font-family:system-ui,sans-serif"><h1>' . esc_html( $cname ) . '</h1><p>' . esc_html( $ssr_desc ) . '</p></main>';
                }
            } elseif ( is_singular( 'post' ) ) {
                $pid = get_queried_object_id();
                $post_obj = get_post( $pid );
                if ( $post_obj ) {
                    $atitle    = wp_strip_all_tags( get_the_title( $pid ) );
                    $adesc     = wp_strip_all_tags( get_the_excerpt( $pid ) ?: $post_obj->post_content );
                    $adesc     = mb_substr( preg_replace( '/\s+/', ' ', trim( $adesc ) ), 0, 158 );
                    $aurl      = get_permalink( $pid );
                    $ssr_title = $atitle . ' | BASSFIT Perú';
                    $ssr_desc  = $adesc;
                    $ssr_canon = $aurl;
                    $ld_art    = array(
                        '@context'         => 'https://schema.org',
                        '@type'            => 'Article',
                        'headline'         => $atitle,
                        'description'      => $adesc,
                        'mainEntityOfPage' => $aurl,
                        'publisher'        => array( '@type' => 'Organization', 'name' => 'BASSFIT Perú' ),
                    );
                    $ssr_ld   = '<script type="application/ld+json">' . wp_json_encode( $ld_art, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . '</script>';
                    $ssr_root = '<main style="max-width:960px;margin:0 auto;padding:24px;font-family:system-ui,sans-serif"><article><h1>' . esc_html( $atitle ) . '</h1><p>' . esc_html( $adesc ) . '</p></article></main>';
                }
            }

            if ( '' !== $ssr_title ) {
                $html = preg_replace( '#<title>.*?</title>#is', '<title>' . esc_html( $ssr_title ) . '</title>', $html, 1 );
                $html = preg_replace( '#<meta\s+property=["\']og:title["\']\s+content=["\'][^"\']*["\']\s*/?>#i', '<meta property="og:title" content="' . esc_attr( $ssr_title ) . '" />', $html, 1 );
                $html = preg_replace( '#<meta\s+name=["\']twitter:title["\']\s+content=["\'][^"\']*["\']\s*/?>#i', '<meta name="twitter:title" content="' . esc_attr( $ssr_title ) . '" />', $html, 1 );
            }
            if ( '' !== $ssr_desc ) {
                $html = preg_replace( '#<meta\s+name=["\']description["\']\s+content=["\'][^"\']*["\']\s*/?>#i', '<meta name="description" content="' . esc_attr( $ssr_desc ) . '" />', $html, 1 );
                $html = preg_replace( '#<meta\s+property=["\']og:description["\']\s+content=["\'][^"\']*["\']\s*/?>#i', '<meta property="og:description" content="' . esc_attr( $ssr_desc ) . '" />', $html, 1 );
                $html = preg_replace( '#<meta\s+name=["\']twitter:description["\']\s+content=["\'][^"\']*["\']\s*/?>#i', '<meta name="twitter:description" content="' . esc_attr( $ssr_desc ) . '" />', $html, 1 );
            }
            if ( '' !== $ssr_canon ) {
                $html = preg_replace( '#<link\s+rel=["\']canonical["\']\s+href=["\'][^"\']*["\']\s*/?>#i', '<link rel="canonical" href="' . esc_url( $ssr_canon ) . '" />', $html, 1 );
                $html = preg_replace( '#<meta\s+property=["\']og:url["\']\s+content=["\'][^"\']*["\']\s*/?>#i', '<meta property="og:url" content="' . esc_url( $ssr_canon ) . '" />', $html, 1 );
            }
            if ( '' !== $ssr_img ) {
                $html = preg_replace( '#<meta\s+property=["\']og:image["\']\s+content=["\'][^"\']*["\']\s*/?>#i', '<meta property="og:image" content="' . esc_url( $ssr_img ) . '" />', $html, 1 );
                $html = preg_replace( '#<meta\s+name=["\']twitter:image["\']\s+content=["\'][^"\']*["\']\s*/?>#i', '<meta name="twitter:image" content="' . esc_url( $ssr_img ) . '" />', $html, 1 );
            }
            if ( '' !== $ssr_ld ) {
                $html = str_ireplace( '</head>', $ssr_ld . "\n</head>", $html );
            }
            if ( '' !== $ssr_root ) {
                $html = preg_replace( '#<div id="root"[^>]*>.*?</div>#is', '<div id="root">' . $ssr_root . '</div>', $html, 1 );
            }

            echo $html;
            exit;
        }
    }

    /**
     * Limpia la barra superior (Admin Bar) para dejarla 100% en español y sin distractores.
     */
    public function clean_up_admin_bar( $wp_admin_bar ) {
        $wp_admin_bar->remove_node( 'wp-logo' );
        $wp_admin_bar->remove_node( 'comments' );
        $wp_admin_bar->remove_node( 'updates' );
        $wp_admin_bar->remove_node( 'new-page' );
        $wp_admin_bar->remove_node( 'new-user' );
        $wp_admin_bar->remove_node( 'archive' );
        $wp_admin_bar->remove_node( 'view-store' );
        $wp_admin_bar->remove_node( 'view-site' );

        $site_node = $wp_admin_bar->get_node( 'site-name' );
        if ( $site_node ) {
            $site_node->title = '🌐 Ver Página Web Bassfit Perú';
            $site_node->href  = home_url( '/index.php' );
            $site_node->meta  = array( 'target' => '_blank' );
            $wp_admin_bar->add_node( $site_node );
        }
    }

    /**
     * Reemplaza el escritorio confuso de WordPress por un Panel de Control Bassfit limpio y en español.
     */
    public function setup_bassfit_dashboard() {
        global $wp_meta_boxes;
        $wp_meta_boxes['dashboard'] = array();

        wp_add_dashboard_widget(
            'bassfit_welcome_panel',
            '⚡ PANEL DE ADMINISTRACIÓN — BASSFIT PERÚ',
            array( $this, 'render_bassfit_dashboard_widget' )
        );
    }

    public function render_bassfit_dashboard_widget() {
        ?>
        <div style="padding:10px 6px;">
            <div style="background:#0f172a;color:#fff;padding:20px 24px;border-radius:14px;border-bottom:4px solid #ff5500;margin-bottom:20px;">
                <h2 style="color:#fff;margin:0;font-size:20px;font-weight:800;">👋 ¡Bienvenido al Panel Oficial de Bassfit Perú!</h2>
                <p style="color:#cbd5e1;margin:6px 0 0 0;font-size:14px;">Selecciona qué deseas hacer hoy. Cualquier cambio que guardes aquí se actualiza automáticamente en <strong>bassfitperu.com</strong>:</p>
            </div>

            <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(230px, 1fr));gap:14px;">
                <a href="<?php echo esc_url( admin_url( 'edit.php?post_type=product' ) ); ?>" style="display:block;text-decoration:none;background:#fff7ed;border:2px solid #ff5500;border-radius:12px;padding:18px;">
                    <div style="font-size:24px;margin-bottom:6px;">📦</div>
                    <div style="font-weight:800;color:#0f172a;font-size:15px;">Ver / Editar Productos</div>
                    <div style="color:#475569;font-size:12px;margin-top:4px;">Cambiar precios en S/, stock o videos de los 36 productos.</div>
                </a>

                <a href="<?php echo esc_url( admin_url( 'admin.php?page=bassfit-inventario' ) ); ?>" style="display:block;text-decoration:none;background:#ecfdf5;border:2px solid #10b981;border-radius:12px;padding:18px;">
                    <div style="font-size:24px;margin-bottom:6px;">📊</div>
                    <div style="font-weight:800;color:#065f46;font-size:15px;">Gestión de Inventario</div>
                    <div style="color:#047857;font-size:12px;margin-top:4px;">Control de stock, alertas de agotados y registro de movimientos.</div>
                </a>

                <a href="<?php echo esc_url( admin_url( 'post-new.php?post_type=product' ) ); ?>" style="display:block;text-decoration:none;background:#f8fafc;border:1px solid #cbd5e1;border-radius:12px;padding:18px;">
                    <div style="font-size:24px;margin-bottom:6px;">➕</div>
                    <div style="font-weight:800;color:#0f172a;font-size:15px;">Crear Nuevo Producto</div>
                    <div style="color:#475569;font-size:12px;margin-top:4px;">Agregar un implemento nuevo al catálogo de la tienda.</div>
                </a>

                <a href="<?php echo esc_url( admin_url( 'admin.php?page=bassfit-videos-web' ) ); ?>" style="display:block;text-decoration:none;background:#f8fafc;border:1px solid #cbd5e1;border-radius:12px;padding:18px;">
                    <div style="font-size:24px;margin-bottom:6px;">🎬</div>
                    <div style="font-weight:800;color:#0f172a;font-size:15px;">Subir Videos de la Web</div>
                    <div style="color:#475569;font-size:12px;margin-top:4px;">Subir un archivo .mp4 desde tu PC/celular o pegar un link de YouTube.</div>
                </a>

                <a href="<?php echo esc_url( admin_url( 'post-new.php' ) ); ?>" style="display:block;text-decoration:none;background:#f8fafc;border:1px solid #cbd5e1;border-radius:12px;padding:18px;">
                    <div style="font-size:24px;margin-bottom:6px;">📝</div>
                    <div style="font-weight:800;color:#0f172a;font-size:15px;">Escribir Artículo / Noticia</div>
                    <div style="color:#475569;font-size:12px;margin-top:4px;">Publicar un consejo de entrenamiento o nutrición en Noticias.</div>
                </a>

                <a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-orders' ) ); ?>" style="display:block;text-decoration:none;background:#f8fafc;border:1px solid #cbd5e1;border-radius:12px;padding:18px;">
                    <div style="font-size:24px;margin-bottom:6px;">🛒</div>
                    <div style="font-weight:800;color:#0f172a;font-size:15px;">Ver Pedidos Recibidos</div>
                    <div style="color:#475569;font-size:12px;margin-top:4px;">Revisar las órdenes generadas por los clientes desde el carrito.</div>
                </a>

                <a href="<?php echo esc_url( admin_url( 'edit.php?post_type=bassfit_reclamo' ) ); ?>" style="display:block;text-decoration:none;background:#f8fafc;border:1px solid #cbd5e1;border-radius:12px;padding:18px;">
                    <div style="font-size:24px;margin-bottom:6px;">📖</div>
                    <div style="font-weight:800;color:#0f172a;font-size:15px;">Libro de Reclamaciones</div>
                    <div style="color:#475569;font-size:12px;margin-top:4px;">Consultar hojas de reclamación registradas (INDECOPI).</div>
                </a>
            </div>

            <div style="margin-top:18px;text-align:right;">
                <a href="https://bassfitperu.com/" target="_blank" class="button button-primary" style="background:#ff5500;border-color:#e04a00;color:#fff;font-weight:800;padding:6px 18px;border-radius:8px;">
                    🌐 Abrir Página Web Bassfit Perú ↗
                </a>
            </div>
        </div>
        <?php
    }

    /**
     * Oculta todas las casillas innecesarias de WooCommerce/WordPress que confunden al editar un producto.
     */
    public function clean_up_product_admin_screen() {
        ?>
        <style>
            /* Ocultar avisos promocionales molestos de WooCommerce / WordPress */
            .woocommerce-layout__header, .woocommerce-store-alerts, #wp-admin-bar-comments,
            #wp-admin-bar-updates, #contextual-help-link-wrap,
            #preview-action, #post-preview, #minor-publishing-actions,
            .misc-pub-post-status, .misc-pub-visibility, #catalog-visibility {
                display: none !important;
            }
            <?php if ( ! isset( $_GET['modo_avanzado'] ) ) : ?>
            /* ============================================================
               TEMA GLOBAL BASSFIT PARA TODO WORDPRESS ADMIN
               ============================================================ */
            body.wp-admin {
                background: #f1f5f9 !important;
            }
            #wpadminbar, #adminmenuback, #adminmenuwrap, #adminmenu {
                background: #0f172a !important;
            }
            #adminmenu .wp-has-current-submenu .wp-submenu,
            #adminmenu .opensub .wp-submenu {
                background: #1e293b !important;
            }
            #adminmenu li.current a.menu-top,
            #adminmenu li.wp-has-current-submenu a.wp-has-current-submenu,
            #adminmenu li.menu-top:hover,
            #adminmenu li.opensub > a.menu-top {
                background: #ff5500 !important;
                color: #ffffff !important;
            }
            #wpbody-content .wrap > h1,
            #wpbody-content .wrap > h1.wp-heading-inline {
                color: #0f172a !important;
                font-weight: 900 !important;
                letter-spacing: -0.02em !important;
            }
            .wrap .page-title-action,
            .wp-core-ui .button-primary {
                background: #ff5500 !important;
                border-color: #e04a00 !important;
                color: #ffffff !important;
                font-weight: 800 !important;
                border-radius: 8px !important;
                box-shadow: 0 3px 10px rgba(255, 85, 0, 0.2) !important;
                text-shadow: none !important;
            }
            .wrap .page-title-action:hover,
            .wp-core-ui .button-primary:hover {
                background: #e04a00 !important;
                color: #ffffff !important;
            }
            .wp-core-ui .button,
            .wp-core-ui .button-secondary {
                border-radius: 8px !important;
                border-color: #cbd5e1 !important;
                color: #0f172a !important;
                font-weight: 600 !important;
            }
            .wp-list-table {
                border: 2px solid #cbd5e1 !important;
                border-radius: 12px !important;
                overflow: hidden !important;
                background: #ffffff !important;
                box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04) !important;
            }
            .wp-list-table thead th,
            .wp-list-table tfoot th {
                background: #0f172a !important;
                color: #ffffff !important;
                font-weight: 700 !important;
                border-bottom: 2px solid #ff5500 !important;
            }
            .wp-list-table thead th a,
            .wp-list-table tfoot th a {
                color: #ffffff !important;
            }
            .wp-admin input[type="text"],
            .wp-admin input[type="number"],
            .wp-admin input[type="url"],
            .wp-admin input[type="email"],
            .wp-admin input[type="password"],
            .wp-admin input[type="date"],
            .wp-admin input[type="search"],
            .wp-admin select,
            .wp-admin textarea {
                border-radius: 8px !important;
                border: 1px solid #cbd5e1 !important;
            }
            .wp-admin input:focus,
            .wp-admin select:focus,
            .wp-admin textarea:focus {
                border-color: #ff5500 !important;
                box-shadow: 0 0 0 2px rgba(255, 85, 0, 0.15) !important;
                outline: none !important;
            }
            .postbox, .card {
                background: #f8fafc !important;
                border: 2px solid #cbd5e1 !important;
                border-radius: 12px !important;
                overflow: hidden !important;
                box-shadow: 0 2px 8px rgba(15, 23, 42, 0.04) !important;
            }
            .postbox .postbox-header {
                background: #0f172a !important;
                border-bottom: 2px solid #ff5500 !important;
                padding: 6px 14px !important;
            }
            .postbox .postbox-header h2 {
                color: #ffffff !important;
                font-weight: 800 !important;
                font-size: 13px !important;
            }
            .postbox .handle-actions button,
            .postbox .toggle-indicator {
                color: #cbd5e1 !important;
            }
            .postbox .inside {
                background: #ffffff !important;
                padding: 14px 16px !important;
                margin: 0 !important;
            }
            <?php endif; ?>
        </style>
        <?php
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        $is_noticias_type = $screen && in_array( $screen->post_type, array( 'post', 'bassfit_actividad', 'bassfit_aprende', 'bassfit_reclamo' ), true );
        if ( ! $screen || ( 'product' !== $screen->post_type && ! $is_noticias_type ) ) {
            return;
        }
        ?>
        <style>
            /* Ocultar pestañas y casillas innecesarias de WooCommerce para dejar solo lo importante */
            #postcustom, #commentsdiv, #commentstatusdiv, #slugdiv, #tagsdiv-product_tag,
            #product_branddiv, #woocommerce-product-data, #postexcerpt,
            #fifu_metabox, [id*="fifu"], [id*="external_image"],
            .shipping_options, .linked_product_options, .attribute_options,
            .advanced_options, ._tax_status_field, ._tax_class_field, ._sale_price_field,
            label[for="_virtual"], label[for="_downloadable"],
            [id*="hostinger"], [class*="hostinger-ai"], #hts_ai_assistant_metabox {
                display: none !important;
            }
            <?php if ( ! isset( $_GET['modo_avanzado'] ) ) : ?>
            /* Editor de Producto en una sola columna centrada (sin barra lateral derecha ni solapamientos) */
            #poststuff #post-body.columns-2 {
                margin-right: 0 !important;
                max-width: 860px !important;
                margin-left: auto !important;
            }
            #poststuff #post-body.columns-2 #post-body-content,
            #post-body.columns-2 #postbox-container-1,
            #post-body.columns-2 #postbox-container-2 {
                float: none !important;
                width: 100% !important;
                margin-right: 0 !important;
                position: relative !important;
                z-index: 2 !important;
            }
            #poststuff #post-body.columns-2 #side-sortables {
                width: 100% !important;
                min-height: 0 !important;
            }
            /* Estilo unificado Bassfit para todos los recuadros de Producto */
            #titlediv #title {
                border-radius: 10px !important;
                border: 2px solid #cbd5e1 !important;
                padding: 10px 14px !important;
                font-size: 20px !important;
                font-weight: 800 !important;
                color: #0f172a !important;
                height: auto !important;
            }
            #titlediv #title:focus {
                border-color: #ff5500 !important;
                box-shadow: 0 0 0 2px rgba(255, 85, 0, 0.15) !important;
            }
            #poststuff .postbox {
                background: #f8fafc !important;
                border: 2px solid #cbd5e1 !important;
                border-radius: 12px !important;
                overflow: hidden !important;
                margin-top: 14px !important;
                margin-bottom: 16px !important;
                box-shadow: 0 2px 8px rgba(15, 23, 42, 0.04) !important;
            }
            #poststuff .postbox .postbox-header {
                background: #0f172a !important;
                border-bottom: 2px solid #ff5500 !important;
                padding: 6px 14px !important;
            }
            #poststuff .postbox .postbox-header h2 {
                color: #ffffff !important;
                font-weight: 800 !important;
                font-size: 13px !important;
                letter-spacing: 0.01em !important;
            }
            #poststuff .postbox .handle-actions button,
            #poststuff .postbox .toggle-indicator {
                color: #cbd5e1 !important;
            }
            #poststuff .postbox .inside {
                background: #ffffff !important;
                padding: 14px 16px !important;
                margin: 0 !important;
            }
            #postimagediv, #woocommerce-product-images, #bassfit_featured_product_box {
                border: 2px solid #ff5500 !important;
                position: relative !important;
                z-index: 10 !important;
            }
            #submitdiv #major-publishing-actions {
                background: #f8fafc !important;
                border-top: 1px solid #e2e8f0 !important;
                padding: 16px !important;
            }
            #submitdiv #publishing-action {
                display: none !important;
            }
            .bf-bottom-action-row {
                display: block !important;
                width: 100% !important;
                margin-top: 10px !important;
            }
            .bf-btn-publish-big {
                width: 100% !important;
                display: block !important;
                background: #ff5500 !important;
                border: 2px solid #e04a00 !important;
                color: #ffffff !important;
                font-weight: 800 !important;
                font-size: 15px !important;
                padding: 14px 20px !important;
                border-radius: 10px !important;
                cursor: pointer !important;
                text-align: center !important;
                box-shadow: 0 4px 12px rgba(255, 85, 0, 0.25) !important;
            }
            .bf-btn-publish-big:hover { background: #e04a00 !important; }
            <?php endif; ?>
        </style>
        <script>
        jQuery(function($){
            var $title = $('#titlediv');
            var $imgBox = $('#postimagediv');
            var $galBox = $('#woocommerce-product-images');
            var $featBox = $('#bassfit_featured_product_box');
            if ($title.length) {
                if ($featBox.length) {
                    $featBox.removeClass('closed').insertAfter($title);
                }
                if ($galBox.length) {
                    $galBox.removeClass('closed').insertAfter($title);
                }
                if ($imgBox.length) {
                    $imgBox.removeClass('closed').insertAfter($title);
                }
            }
            $('.postbox').each(function(){
                var txt = $(this).find('.hndle, h2').first().text().toLowerCase();
                var fullTxt = $(this).text().toLowerCase();
                if (
                    txt.indexOf('tono de voz') !== -1 ||
                    txt.indexOf('tone of voice') !== -1 ||
                    txt.indexOf('asistente') !== -1 ||
                    txt.indexOf('hostinger') !== -1 ||
                    txt.indexOf('imagen destacada externa') !== -1 ||
                    txt.indexOf('external featured') !== -1 ||
                    (fullTxt.indexOf('tono de voz') !== -1 && fullTxt.indexOf('longitud') !== -1)
                ) {
                    $(this).hide();
                }
            });
            $('label, th, .form-field').each(function(){
                var t = $(this).text().trim().toLowerCase();
                if (t.indexOf('tono de voz') !== -1 || t.indexOf('tone of voice') !== -1 || t === 'longitud' || t.indexOf('longitud:') === 0) {
                    $(this).closest('.postbox, .form-field, tr, div').hide();
                }
            });
        });
        </script>
        <?php
    }

    public function register_featured_product_metabox() {
        add_meta_box(
            'bassfit_featured_product_box',
            '⭐ Destacar en la Página Principal',
            array( $this, 'render_featured_product_metabox' ),
            'product',
            'normal',
            'high'
        );
    }

    public function render_featured_product_metabox( $post ) {
        $product     = function_exists( 'wc_get_product' ) ? wc_get_product( $post->ID ) : null;
        $is_featured = $product ? $product->is_featured() : false;
        wp_nonce_field( 'bassfit_save_featured', 'bassfit_featured_nonce' );
        ?>
        <label style="display:flex;align-items:center;gap:10px;font-size:14px;font-weight:700;cursor:pointer;padding:6px 0;">
            <input type="checkbox" name="bassfit_featured_product" value="1" <?php checked( $is_featured ); ?> style="width:18px;height:18px;" />
            <span>Destacar este producto en la página principal (los destacados rotan automáticamente en el inicio)</span>
        </label>
        <?php
    }

    public function save_featured_product_metabox( $post_id ) {
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
            return;
        }
        if ( empty( $_POST['bassfit_featured_nonce'] ) || ! wp_verify_nonce( $_POST['bassfit_featured_nonce'], 'bassfit_save_featured' ) ) {
            return;
        }
        if ( ! current_user_can( 'edit_post', $post_id ) || ! function_exists( 'wc_get_product' ) ) {
            return;
        }
        $product = wc_get_product( $post_id );
        if ( $product ) {
            $product->set_featured( ! empty( $_POST['bassfit_featured_product'] ) );
            $product->save();
        }
    }

    public function render_draft_checkbox_in_publish_box( $post ) {
        if ( ! $post || ! in_array( $post->post_type, array( 'product', 'bassfit_actividad', 'bassfit_aprende', 'post' ), true ) ) {
            return;
        }
        ?>
        <div class="misc-pub-section" style="padding:12px 16px;border-top:1px solid #f1f5f9;">
            <input type="hidden" name="bassfit_draft_toggle_present" value="1" />
            <input type="hidden" id="bassfit_submit_mode" name="bassfit_submit_mode" value="publish" />
            <div class="bf-bottom-action-row">
                <button type="button" id="bf_btn_publish_now" class="bf-btn-publish-big">🚀 Publicar en la Web</button>
            </div>
        </div>
        <script>
        jQuery(function($){
            $('#bf_btn_publish_now').on('click', function(){
                $('#bassfit_submit_mode').val('publish');
                $('#publish').trigger('click');
            });
        });
        </script>
        <?php
    }

    public function apply_draft_checkbox_status( $data, $postarr ) {
        if ( empty( $_POST['bassfit_draft_toggle_present'] ) || empty( $data['post_type'] ) || ! in_array( $data['post_type'], array( 'product', 'bassfit_actividad', 'bassfit_aprende', 'post' ), true ) ) {
            return $data;
        }
        if ( in_array( $data['post_status'], array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
            return $data;
        }
        $mode = sanitize_key( $_POST['bassfit_submit_mode'] ?? 'publish' );
        if ( 'draft' === $mode ) {
            $data['post_status'] = 'draft';
        } elseif ( 'future' !== $data['post_status'] ) {
            $data['post_status'] = 'publish';
        }
        return $data;
    }

    public function register_videos_admin_menu() {
        add_menu_page(
            'Videos de la Web Bassfit',
            '🎬 Videos de la Web',
            'manage_options',
            'bassfit-videos-web',
            array( $this, 'render_videos_admin_page' ),
            'dashicons-video-alt3',
            27
        );
    }

    public function render_videos_admin_page() {
        if ( isset( $_POST['bassfit_save_global_videos'] ) && check_admin_referer( 'bassfit_global_videos_nonce' ) ) {
            $main_v = esc_url_raw( trim( $_POST['bassfit_main_routine_video_url'] ?? '' ) );
            update_option( 'bassfit_main_routine_video_url', $main_v );
            echo '<div class="notice notice-success is-dismissible"><p><strong>¡Listo! Video guardado y actualizado automáticamente en la página web.</strong></p></div>';
        }
        $main_url = get_option( 'bassfit_main_routine_video_url', '' );
        ?>
        <div class="wrap" style="max-width:780px;margin-top:20px;">
            <div style="background:#0f172a;color:#fff;padding:20px 24px;border-radius:14px;border-bottom:4px solid #ff5500;margin-bottom:20px;">
                <h1 style="color:#fff;margin:0;font-size:22px;font-weight:800;">🎬 GESTOR FÁCIL DE VIDEOS — BASSFIT PERÚ</h1>
                <p style="color:#cbd5e1;margin:6px 0 0 0;font-size:13px;">Sube aquí un video desde tu computadora/celular (o pega un link de YouTube) y se actualizará automáticamente en tu página web.</p>
            </div>

            <form method="post" style="background:#fff;padding:24px;border-radius:14px;border:1px solid #cbd5e1;box-shadow:0 2px 8px rgba(0,0,0,0.05);">
                <?php wp_nonce_field( 'bassfit_global_videos_nonce' ); ?>
                <h2 style="margin-top:0;color:#0f172a;font-size:16px;">1. Video Principal de Rutina (Botón "▶ Ver Video Rutina" del Banner y sección Noticias)</h2>
                <p style="color:#475569;font-size:13px;margin-bottom:12px;">
                    Haz clic en el botón gris <strong>"📂 Subir video desde mi PC / Celular"</strong> para elegir tu archivo <code>.mp4</code>, o pega directamente un link de YouTube:
                </p>
                <div style="display:flex;gap:10px;margin-bottom:18px;">
                    <input type="text" id="bassfit_main_routine_video_url" name="bassfit_main_routine_video_url" value="<?php echo esc_attr( $main_url ); ?>" placeholder="https://www.youtube.com/watch?v=... o archivo .mp4" style="flex:1;padding:10px 12px;font-size:14px;border:1px solid #94a3b8;border-radius:8px;" />
                    <button type="button" class="button" id="bassfit_upload_main_video_btn" style="padding:6px 16px;font-weight:700;border-radius:8px;">📂 Subir video desde mi PC / Celular</button>
                </div>

                <button type="submit" name="bassfit_save_global_videos" value="1" class="button button-primary" style="background:#ff5500;border-color:#e04a00;color:#fff;font-weight:800;font-size:14px;padding:8px 24px;border-radius:8px;cursor:pointer;">
                    💾 GUARDAR VIDEO EN LA WEB
                </button>
            </form>
        </div>
        <script>
        jQuery(document).ready(function($){
            var frame;
            $('#bassfit_upload_main_video_btn').on('click', function(e){
                e.preventDefault();
                if (frame) { frame.open(); return; }
                frame = wp.media({
                    title: 'Selecciona o sube tu video (.mp4)',
                    button: { text: 'Usar este video' },
                    library: { type: 'video' },
                    multiple: false
                });
                frame.on('select', function(){
                    var attachment = frame.state().get('selection').first().toJSON();
                    $('#bassfit_main_routine_video_url').val(attachment.url);
                });
                frame.open();
            });
        });
        </script>
        <?php
    }

    public function register_reclamo_metabox() {
        add_meta_box(
            'bassfit_reclamo_details',
            'Detalle Oficial de la Hoja de Reclamación (INDECOPI - Ley N° 31435)',
            array( $this, 'render_reclamo_metabox' ),
            'bassfit_reclamo',
            'normal',
            'high'
        );

        // Remover metaboxes confusos en Productos
        remove_meta_box( 'postcustom', 'product', 'normal' );
        remove_meta_box( 'commentsdiv', 'product', 'normal' );
        remove_meta_box( 'slugdiv', 'product', 'normal' );
        remove_meta_box( 'tagsdiv-product_tag', 'product', 'side' );

        // Panel súper simple arriba del todo en cada Producto
        add_meta_box(
            'bassfit_easy_product_box',
            '⚡ EDICIÓN FÁCIL BASSFIT — Cambiar Precio, Stock o Video de este Producto',
            array( $this, 'render_easy_product_metabox' ),
            'product',
            'normal',
            'high'
        );

        add_meta_box(
            'bassfit_video_metabox',
            '🎬 Video de este Artículo / Noticia',
            array( $this, 'render_video_metabox' ),
            'post',
            'side',
            'high'
        );
    }

    public function render_easy_product_metabox( $post ) {
        $wc_prod   = function_exists( 'wc_get_product' ) ? wc_get_product( $post->ID ) : null;
        $cur_price = $wc_prod ? $wc_prod->get_price() : get_post_meta( $post->ID, '_price', true );
        $cur_stock = $wc_prod ? $wc_prod->get_stock_quantity() : get_post_meta( $post->ID, '_stock', true );
        $video_url = get_post_meta( $post->ID, '_bassfit_intro_video_url', true );
        $ajax_nonce = wp_create_nonce( 'bassfit_ajax_product_' . $post->ID );
        wp_nonce_field( 'bassfit_save_video_nonce', 'bassfit_video_nonce' );
        ?>
        <div style="background:#f8fafc;border:2px solid #ff5500;border-radius:12px;padding:18px;margin-top:6px;">
            <p style="margin:0 0 14px 0;font-size:13px;color:#334155;">
                <strong>¡No necesitas tocar las demás casillas de abajo!</strong> Cambia aquí directamente el precio, el stock o el video de este producto y dale al botón naranja <strong>"💾 GUARDAR CAMBIOS AHORA"</strong>:
            </p>
            <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(200px, 1fr));gap:16px;margin-bottom:16px;">
                <div>
                    <label style="display:block;font-weight:800;color:#0f172a;margin-bottom:6px;font-size:13px;">💰 Precio en Soles (S/):</label>
                    <input type="number" step="0.01" id="bassfit_easy_price" name="bassfit_easy_price" value="<?php echo esc_attr( $cur_price ); ?>" style="width:100%;padding:10px;font-size:18px;font-weight:800;color:#ff5500;border:1px solid #94a3b8;border-radius:8px;" />
                </div>
                <div>
                    <label style="display:block;font-weight:800;color:#0f172a;margin-bottom:6px;font-size:13px;">📦 Stock Disponible (Unidades):</label>
                    <input type="number" step="1" id="bassfit_easy_stock" name="bassfit_easy_stock" value="<?php echo esc_attr( $cur_stock ); ?>" style="width:100%;padding:10px;font-size:18px;font-weight:800;color:#0f172a;border:1px solid #94a3b8;border-radius:8px;" />
                </div>
            </div>
            <div style="margin-bottom:16px;">
                <label style="display:block;font-weight:800;color:#0f172a;margin-bottom:6px;font-size:13px;">🎬 Video demostrativo de este producto (Opcional — YouTube o archivo .mp4):</label>
                <div style="display:flex;gap:8px;">
                    <input type="text" id="bassfit_prod_video_input" name="bassfit_intro_video_url" value="<?php echo esc_attr( $video_url ); ?>" placeholder="Pega un link de YouTube o usa el botón de al lado para subir un .mp4" style="flex:1;padding:8px 12px;border:1px solid #94a3b8;border-radius:8px;" />
                    <button type="button" class="button" id="bassfit_prod_upload_video_btn" style="font-weight:700;border-radius:8px;">📂 Subir / Elegir Video</button>
                </div>
            </div>
            <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap;">
                <button type="button" id="bassfit_ajax_save_btn" class="button button-primary" style="background:#ff5500;border-color:#e04a00;color:#fff;font-weight:800;font-size:14px;padding:8px 22px;border-radius:8px;cursor:pointer;">
                    💾 GUARDAR CAMBIOS AHORA
                </button>
                <span id="bassfit_ajax_save_status" style="display:none;background:#dcfce7;color:#166534;border:1px solid #86efac;padding:8px 14px;border-radius:8px;font-weight:800;font-size:13px;"></span>
            </div>
        </div>
        <script>
        jQuery(document).ready(function($){
            var pFrame;
            $('#bassfit_prod_upload_video_btn').on('click', function(e){
                e.preventDefault();
                if (pFrame) { pFrame.open(); return; }
                pFrame = wp.media({
                    title: 'Selecciona o sube el video de este producto (.mp4)',
                    button: { text: 'Usar este video' },
                    library: { type: 'video' },
                    multiple: false
                });
                pFrame.on('select', function(){
                    var att = pFrame.state().get('selection').first().toJSON();
                    $('#bassfit_prod_video_input').val(att.url);
                });
                pFrame.open();
            });

            // Sincronizar con las casillas internas de WooCommerce para evitar sobrescrituras y alertas
            $('#bassfit_easy_price').on('input change', function(){
                $('#_regular_price').val($(this).val());
                $('#_sale_price').val('');
                $(window).off('beforeunload');
                window.onbeforeunload = null;
            });
            $('#bassfit_easy_stock').on('input change', function(){
                $('#_stock').val($(this).val());
                $(window).off('beforeunload');
                window.onbeforeunload = null;
            });

            // Guardado instantáneo por AJAX sin recargar ni pedir "Salir de la página"
            $('#bassfit_ajax_save_btn').on('click', function(e){
                e.preventDefault();
                $(window).off('beforeunload');
                window.onbeforeunload = null;

                var $btn = $(this);
                var $status = $('#bassfit_ajax_save_status');
                $btn.prop('disabled', true).text('⏳ Guardando...');
                $status.hide();

                $.post(ajaxurl, {
                    action: 'bassfit_quick_save_product',
                    post_id: <?php echo intval( $post->ID ); ?>,
                    nonce: '<?php echo esc_js( $ajax_nonce ); ?>',
                    price: $('#bassfit_easy_price').val(),
                    stock: $('#bassfit_easy_stock').val(),
                    video: $('#bassfit_prod_video_input').val()
                }, function(resp){
                    $btn.prop('disabled', false).text('💾 GUARDAR CAMBIOS AHORA');
                    if (resp && resp.success) {
                        $('#_regular_price').val(resp.data.price);
                        $('#_sale_price').val('');
                        $('#_stock').val(resp.data.stock);
                        $(window).off('beforeunload');
                        window.onbeforeunload = null;
                        $status.html('✅ ¡GUARDADO CON ÉXITO! Precio: S/ ' + resp.data.price + ' | Stock: ' + resp.data.stock + ' unid.').fadeIn(200);
                    } else {
                        alert('Error al guardar: ' + (resp && resp.data ? resp.data : 'Intenta nuevamente'));
                    }
                });
            });
        });
        </script>
        <?php
    }

    public function handle_ajax_quick_save_product() {
        $post_id = isset( $_POST['post_id'] ) ? intval( $_POST['post_id'] ) : 0;
        if ( ! $post_id || ! check_ajax_referer( 'bassfit_ajax_product_' . $post_id, 'nonce', false ) ) {
            wp_send_json_error( 'Sesión expirada, recarga la página.' );
        }
        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            wp_send_json_error( 'Sin permisos.' );
        }
        $wc_prod = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;
        if ( ! $wc_prod ) {
            wp_send_json_error( 'Producto no encontrado.' );
        }
        $new_price = isset( $_POST['price'] ) && '' !== $_POST['price'] ? (string) floatval( $_POST['price'] ) : $wc_prod->get_price();
        $new_stock = isset( $_POST['stock'] ) && '' !== $_POST['stock'] ? intval( $_POST['stock'] ) : (int) $wc_prod->get_stock_quantity();
        $new_video = isset( $_POST['video'] ) ? esc_url_raw( trim( $_POST['video'] ) ) : '';

        $wc_prod->set_regular_price( $new_price );
        $wc_prod->set_sale_price( '' );
        $wc_prod->set_price( $new_price );
        $wc_prod->set_manage_stock( true );
        $wc_prod->set_stock_quantity( $new_stock );
        $wc_prod->set_stock_status( $new_stock > 0 ? 'instock' : 'outofstock' );
        $wc_prod->save();

        update_post_meta( $post_id, '_regular_price', $new_price );
        update_post_meta( $post_id, '_sale_price', '' );
        update_post_meta( $post_id, '_price', $new_price );
        update_post_meta( $post_id, '_stock', $new_stock );
        update_post_meta( $post_id, '_bassfit_intro_video_url', $new_video );

        if ( function_exists( 'wc_delete_product_transients' ) ) {
            wc_delete_product_transients( $post_id );
        }

        wp_send_json_success( array(
            'price' => $new_price,
            'stock' => $new_stock,
            'video' => $new_video,
        ) );
    }

    public function render_video_metabox( $post ) {
        $video_url = get_post_meta( $post->ID, '_bassfit_intro_video_url', true );
        $main_url  = get_option( 'bassfit_main_routine_video_url', '' );
        $is_main   = ( ! empty( $video_url ) && $video_url === $main_url );
        wp_nonce_field( 'bassfit_save_video_nonce', 'bassfit_video_nonce' );
        ?>
        <p style="margin-bottom:6px;font-size:12px;color:#334155;">
            Pega aquí un enlace de <strong>YouTube</strong> o sube un archivo <strong>.mp4</strong>:
        </p>
        <input type="url" name="bassfit_intro_video_url" value="<?php echo esc_attr( $video_url ); ?>" placeholder="https://www.youtube.com/watch?v=..." style="width:100%;margin-bottom:8px;" />
        <label style="display:flex;align-items:center;gap:6px;font-size:12px;color:#0f172a;cursor:pointer;">
            <input type="checkbox" name="bassfit_set_as_main_video" value="1" <?php checked( $is_main ); ?> />
            <span>Usar también como <strong>Video Principal de Rutina</strong> de la web</span>
        </label>
        <?php
    }

    public function save_video_metabox( $post_id ) {
        if ( ! isset( $_POST['bassfit_video_nonce'] ) || ! wp_verify_nonce( $_POST['bassfit_video_nonce'], 'bassfit_video_nonce' ) && ! wp_verify_nonce( $_POST['bassfit_video_nonce'], 'bassfit_save_video_nonce' ) ) {
            return;
        }
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
            return;
        }
        if ( isset( $_POST['bassfit_intro_video_url'] ) ) {
            $url = esc_url_raw( trim( $_POST['bassfit_intro_video_url'] ) );
            update_post_meta( $post_id, '_bassfit_intro_video_url', $url );
            if ( ! empty( $_POST['bassfit_set_as_main_video'] ) && ! empty( $url ) ) {
                update_option( 'bassfit_main_routine_video_url', $url );
            }
        }
        if ( 'product' === get_post_type( $post_id ) && function_exists( 'wc_get_product' ) ) {
            if ( isset( $_POST['bassfit_easy_price'] ) && '' !== $_POST['bassfit_easy_price'] ) {
                $new_p = (string) floatval( $_POST['bassfit_easy_price'] );
                update_post_meta( $post_id, '_regular_price', $new_p );
                update_post_meta( $post_id, '_sale_price', '' );
                update_post_meta( $post_id, '_price', $new_p );
            }
            if ( isset( $_POST['bassfit_easy_stock'] ) && '' !== $_POST['bassfit_easy_stock'] ) {
                $new_s = intval( $_POST['bassfit_easy_stock'] );
                update_post_meta( $post_id, '_manage_stock', 'yes' );
                update_post_meta( $post_id, '_stock', $new_s );
                update_post_meta( $post_id, '_stock_status', $new_s > 0 ? 'instock' : 'outofstock' );
            }
            if ( function_exists( 'wc_delete_product_transients' ) ) {
                wc_delete_product_transients( $post_id );
            }
        }
    }

    public function render_reclamo_metabox( $post ) {
        $estado     = (string) get_post_meta( $post->ID, '_reclamo_estado', true ) ?: 'PENDIENTE DE RESPUESTA';
        $respuesta  = (string) get_post_meta( $post->ID, '_reclamo_respuesta', true );
        $fecha_resp = (string) get_post_meta( $post->ID, '_reclamo_fecha_respuesta', true );
        $fields = array(
            'Código Oficial'        => get_post_meta( $post->ID, '_reclamo_codigo', true ),
            'Estado'                => $estado,
            'Fecha Legal'           => get_post_meta( $post->ID, '_reclamo_fecha', true ),
            'Nombre / Razón Social' => get_post_meta( $post->ID, '_reclamo_nombre', true ),
            'Documento'             => get_post_meta( $post->ID, '_reclamo_tipo_doc', true ) . ' ' . get_post_meta( $post->ID, '_reclamo_num_doc', true ),
            'Teléfono / WhatsApp'   => get_post_meta( $post->ID, '_reclamo_telefono', true ),
            'Correo Electrónico'    => get_post_meta( $post->ID, '_reclamo_email', true ),
            'Domicilio'             => get_post_meta( $post->ID, '_reclamo_direccion', true ),
            'Bien Contratado'       => strtoupper( (string) get_post_meta( $post->ID, '_reclamo_tipo_bien', true ) ) . ' - ' . get_post_meta( $post->ID, '_reclamo_descripcion_bien', true ),
            'Monto Reclamado (S/)'  => get_post_meta( $post->ID, '_reclamo_monto', true ),
            'Tipo (Reclamo/Queja)'  => strtoupper( (string) get_post_meta( $post->ID, '_reclamo_tipo_reclamo', true ) ),
            'Detalle de los Hechos' => get_post_meta( $post->ID, '_reclamo_detalle', true ),
            'Pedido del Consumidor' => get_post_meta( $post->ID, '_reclamo_pedido', true ),
        );
        echo '<table class="widefat striped" style="margin-top:10px;"><tbody>';
        foreach ( $fields as $label => $val ) {
            echo '<tr><th style="width:220px;font-weight:700;">' . esc_html( $label ) . '</th><td>' . nl2br( esc_html( (string) $val ) ) . '</td></tr>';
        }
        echo '</tbody></table>';

        wp_nonce_field( 'bassfit_save_reclamo_resp', 'bassfit_reclamo_resp_nonce' );
        ?>
        <div style="margin-top:18px;padding:16px;background:#f8fafc;border:2px solid #ff5500;border-radius:12px;">
            <h3 style="margin:0 0 8px 0;color:#0f172a;font-size:14px;font-weight:800;">📩 Respuesta Formal de Bassfit Perú (Acciones Adoptadas)</h3>
            <?php if ( $fecha_resp ) : ?>
                <p style="margin:0 0 10px 0;color:#047857;font-weight:700;font-size:12px;">✔ Última respuesta registrada el: <?php echo esc_html( $fecha_resp ); ?></p>
            <?php endif; ?>
            <textarea name="bassfit_reclamo_respuesta" rows="5" style="width:100%;padding:10px;border-radius:8px;" placeholder="Escribe aquí las acciones adoptadas y la respuesta oficial para el consumidor..."><?php echo esc_textarea( $respuesta ); ?></textarea>
            <div style="margin-top:10px;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;">
                <label style="font-weight:600;font-size:13px;">
                    <input type="checkbox" name="bassfit_reclamo_enviar_email" value="1" checked />
                    Enviar esta respuesta por correo electrónico al consumidor
                </label>
                <button type="submit" name="bassfit_save_reclamo_btn" value="1" class="button button-primary" style="background:#ff5500;border-color:#e04a00;padding:8px 20px;font-weight:800;">
                    💾 Guardar y Enviar Respuesta
                </button>
            </div>
        </div>
        <?php
    }

    public function save_reclamo_response_metabox( $post_id ) {
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
            return;
        }
        if ( empty( $_POST['bassfit_reclamo_resp_nonce'] ) || ! wp_verify_nonce( $_POST['bassfit_reclamo_resp_nonce'], 'bassfit_save_reclamo_resp' ) ) {
            return;
        }
        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            return;
        }
        $respuesta = isset( $_POST['bassfit_reclamo_respuesta'] ) ? sanitize_textarea_field( wp_unslash( $_POST['bassfit_reclamo_respuesta'] ) ) : '';
        if ( '' === trim( $respuesta ) ) {
            return;
        }

        $fecha_resp = current_time( 'd/m/Y H:i' );
        update_post_meta( $post_id, '_reclamo_respuesta', $respuesta );
        update_post_meta( $post_id, '_reclamo_fecha_respuesta', $fecha_resp );
        update_post_meta( $post_id, '_reclamo_estado', 'ATENDIDO (' . $fecha_resp . ')' );

        $codigo = (string) get_post_meta( $post_id, '_reclamo_codigo', true );
        $email  = sanitize_email( (string) get_post_meta( $post_id, '_reclamo_email', true ) );
        $nombre = (string) get_post_meta( $post_id, '_reclamo_nombre', true );

        // Actualizar también el archivo privado de evidencia (custodia 2 años)
        $upload_dir = wp_upload_dir();
        $audit_file = trailingslashit( $upload_dir['basedir'] ) . 'bassfit-private/reclamaciones-audit.json';
        if ( file_exists( $audit_file ) ) {
            $existing = json_decode( file_get_contents( $audit_file ), true );
            if ( is_array( $existing ) ) {
                foreach ( $existing as &$row ) {
                    if ( isset( $row['codigo'] ) && $row['codigo'] === $codigo ) {
                        $row['respuesta']      = $respuesta;
                        $row['fechaRespuesta'] = $fecha_resp;
                        $row['estado']         = 'ATENDIDO';
                    }
                }
                unset( $row );
                file_put_contents( $audit_file, wp_json_encode( $existing, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ), LOCK_EX );
            }
        }

        if ( ! empty( $_POST['bassfit_reclamo_enviar_email'] ) && is_email( $email ) ) {
            $subject = '[BASSFIT PERÚ] Respuesta Oficial a su Hoja de Reclamación N° ' . $codigo;
            $body    = "Estimado/a {$nombre},\n\n"
                     . "En atención a su Hoja de Reclamación Virtual N° {$codigo}, le comunicamos la respuesta formal de BASSFIT PERÚ:\n\n"
                     . "----------------------------------------------------------------\n"
                     . "{$respuesta}\n"
                     . "----------------------------------------------------------------\n"
                     . "Fecha de respuesta: {$fecha_resp}\n\n"
                     . "Atentamente,\n"
                     . "Equipo de Atención al Cliente — BASSFIT PERÚ (BassFit S.A.C. · RUC: 20615866459 · Jr. Apolo Nro. 308, Dpto. 201, Santiago de Surco, Lima)\n";
            @wp_mail( $email, $subject, $body );
        }
    }

    public function render_reclamaciones_export_button( $which ) {
        global $typenow;
        if ( 'top' !== $which || 'bassfit_reclamo' !== $typenow ) {
            return;
        }
        $url = wp_nonce_url( admin_url( 'admin-post.php?action=bassfit_export_reclamaciones' ), 'bassfit_export_rec' );
        echo '<div class="alignleft actions"><a href="' . esc_url( $url ) . '" class="button button-primary" style="background:#ff5500;border-color:#e04a00;">📥 Descargar Excel / CSV (Respaldo 2 años)</a></div>';
    }

    public function handle_export_reclamaciones_csv() {
        if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( 'No autorizado', 403 );
        }
        check_admin_referer( 'bassfit_export_rec' );

        $posts = get_posts( array(
            'post_type'      => 'bassfit_reclamo',
            'post_status'    => array( 'publish', 'draft', 'private' ),
            'posts_per_page' => -1,
            'orderby'        => 'date',
            'order'          => 'DESC',
        ) );

        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename=libro-reclamaciones-bassfit-' . gmdate( 'Y-m-d' ) . '.csv' );
        $out = fopen( 'php://output', 'w' );
        fwrite( $out, "\xEF\xBB\xBF" );
        fputcsv( $out, array( 'Código', 'Fecha Registro', 'Estado', 'Consumidor', 'Tipo Doc', 'N° Doc', 'Teléfono', 'Email', 'Dirección', 'Bien', 'Descripción Bien', 'Monto S/', 'Tipo (Reclamo/Queja)', 'Detalle', 'Pedido', 'Respuesta Bassfit', 'Fecha Respuesta' ) );
        foreach ( $posts as $p ) {
            $id = $p->ID;
            fputcsv( $out, array(
                get_post_meta( $id, '_reclamo_codigo', true ),
                get_post_meta( $id, '_reclamo_fecha', true ),
                get_post_meta( $id, '_reclamo_estado', true ),
                get_post_meta( $id, '_reclamo_nombre', true ),
                get_post_meta( $id, '_reclamo_tipo_doc', true ),
                get_post_meta( $id, '_reclamo_num_doc', true ),
                get_post_meta( $id, '_reclamo_telefono', true ),
                get_post_meta( $id, '_reclamo_email', true ),
                get_post_meta( $id, '_reclamo_direccion', true ),
                get_post_meta( $id, '_reclamo_tipo_bien', true ),
                get_post_meta( $id, '_reclamo_descripcion_bien', true ),
                get_post_meta( $id, '_reclamo_monto', true ),
                get_post_meta( $id, '_reclamo_tipo_reclamo', true ),
                get_post_meta( $id, '_reclamo_detalle', true ),
                get_post_meta( $id, '_reclamo_pedido', true ),
                get_post_meta( $id, '_reclamo_respuesta', true ),
                get_post_meta( $id, '_reclamo_fecha_respuesta', true ),
            ) );
        }
        fclose( $out );
        exit;
    }

    /**
     * Verifica si un producto pertenece a la categoría de Suplementos / Venta Consultiva.
     */
    public function is_consultative_product( $product_id ) {
        if ( ! $product_id ) {
            return false;
        }
        $parent_id = wp_get_post_parent_id( $product_id );
        $check_id  = $parent_id ? $parent_id : $product_id;

        if ( has_term( self::CONSULTATIVE_CATEGORY_SLUGS, 'product_cat', $check_id ) ) {
            return true;
        }

        $sale_mode = get_post_meta( $check_id, '_bassfit_sale_mode', true );
        return ( 'consultative_whatsapp' === $sale_mode );
    }

    public function restrict_supplements_purchasable( $purchasable, $product ) {
        if ( $this->is_consultative_product( $product->get_id() ) ) {
            return false;
        }
        return $purchasable;
    }

    public function validate_add_to_cart_no_supplements( $passed, $product_id, $quantity ) {
        if ( $this->is_consultative_product( $product_id ) ) {
            if ( function_exists( 'wc_add_notice' ) ) {
                wc_add_notice(
                    __( 'Los suplementos y productos de evaluación personalizada requieren asesoría previa por WhatsApp y no admiten compra directa en carrito.', 'bassfit-headless' ),
                    'error'
                );
            }
            return false;
        }
        return $passed;
    }

    public function purge_supplements_from_cart_on_checkout() {
        if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
            return;
        }
        foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
            $product_id = $cart_item['product_id'];
            if ( $this->is_consultative_product( $product_id ) ) {
                WC()->cart->remove_cart_item( $cart_item_key );
                wc_add_notice(
                    __( 'Se removió un producto consultivo del carrito: su venta es exclusivamente vía WhatsApp con un especialista de Bassfit.', 'bassfit-headless' ),
                    'error'
                );
            }
        }
    }

    public function block_supplements_in_rest_order( $order, $request, $creating ) {
        $line_items = $request->get_param( 'line_items' );
        if ( is_array( $line_items ) ) {
            foreach ( $line_items as $item ) {
                $pid = isset( $item['product_id'] ) ? intval( $item['product_id'] ) : 0;
                if ( $this->is_consultative_product( $pid ) ) {
                    return new WP_Error(
                        'bassfit_consultative_product_forbidden',
                        sprintf( 'Seguridad Backend Bassfit: El producto ID %d requiere Venta Consultiva por WhatsApp y no puede procesarse por carrito directo.', $pid ),
                        array( 'status' => 403 )
                    );
                }
            }
        }
        return $order;
    }

    public function block_supplements_in_store_api( $add_to_cart_data, $request ) {
        $pid = isset( $add_to_cart_data['id'] ) ? intval( $add_to_cart_data['id'] ) : 0;
        if ( $this->is_consultative_product( $pid ) && class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                'bassfit_supplement_whatsapp_only',
                'Este producto requiere evaluación personalizada con un asesor de Bassfit vía WhatsApp.',
                403
            );
        }
        return $add_to_cart_data;
    }

    public function register_headless_rest_fields() {
        register_rest_field( 'product', 'bassfit_headless_meta', array(
            'get_callback' => function( $object ) {
                $pid = $object['id'];
                $is_consultative = $this->is_consultative_product( $pid );
                return array(
                    'sale_mode'           => $is_consultative ? 'consultative_whatsapp' : 'direct_cart',
                    'requires_whatsapp'   => $is_consultative,
                    'frontend_id'         => (string) get_post_meta( $pid, '_bassfit_frontend_id', true ),
                    'coach_tip'           => (string) get_post_meta( $pid, '_bassfit_coach_tip', true ),
                    'related_article_ids' => (array) get_post_meta( $pid, '_bassfit_related_posts', true ),
                    'short_video_url'     => (string) get_post_meta( $pid, '_bassfit_intro_video_url', true ),
                );
            },
            'schema' => null,
        ) );

        register_rest_field( 'post', 'bassfit_editorial_meta', array(
            'get_callback' => function( $object ) {
                $post_id = $object['id'];
                return array(
                    'is_evergreen'         => true,
                    'show_dates'           => false,
                    'comments_enabled'     => false,
                    'reading_time_minutes' => (int) get_post_meta( $post_id, '_bassfit_reading_time', true ) ?: 4,
                    'related_product_ids'  => (array) get_post_meta( $post_id, '_bassfit_related_products', true ),
                    'intro_video_url'      => (string) get_post_meta( $post_id, '_bassfit_intro_video_url', true ),
                );
            },
            'schema' => null,
        ) );
    }

    /**
     * Registra endpoints REST oficiales en /wp-json/bassfit/v1/...
     */
    public function register_bassfit_api_routes() {
        register_rest_route( 'bassfit/v1', '/reclamaciones', array(
            'methods'             => 'POST',
            'callback'            => array( $this, 'handle_reclamacion_submission' ),
            'permission_callback' => '__return_true',
        ) );

        register_rest_route( 'bassfit/v1', '/checkout', array(
            'methods'             => 'POST',
            'callback'            => array( $this, 'handle_checkout_submission' ),
            'permission_callback' => '__return_true',
        ) );

        register_rest_route( 'bassfit/v1', '/catalog', array(
            'methods'             => 'GET',
            'callback'            => array( $this, 'handle_catalog_request' ),
            'permission_callback' => '__return_true',
        ) );
    }

    /**
     * Intercepta directamente /api/reclamaciones, /api/checkout y /api/catalog para compatibilidad directa con el frontend.
     */
    public function intercept_direct_api_paths() {
        $uri = isset( $_SERVER['REQUEST_URI'] ) ? strtok( $_SERVER['REQUEST_URI'], '?' ) : '';
        if ( '/api/reclamaciones' === $uri && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
            $raw  = file_get_contents( 'php://input' );
            $data = json_decode( $raw, true );
            $res  = $this->process_reclamacion_data( is_array( $data ) ? $data : array() );
            status_header( $res['status'] );
            header( 'Content-Type: application/json; charset=utf-8' );
            echo wp_json_encode( $res['body'] );
            exit;
        }
        if ( '/api/checkout' === $uri && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
            $raw  = file_get_contents( 'php://input' );
            $data = json_decode( $raw, true );
            $res  = $this->process_checkout_data( is_array( $data ) ? $data : array() );
            status_header( $res['status'] );
            header( 'Content-Type: application/json; charset=utf-8' );
            echo wp_json_encode( $res['body'] );
            exit;
        }
        if ( '/api/catalog' === $uri && 'GET' === $_SERVER['REQUEST_METHOD'] ) {
            $res = $this->get_public_catalog_data();
            status_header( 200 );
            nocache_headers();
            header( 'X-LiteSpeed-Cache-Control: no-cache' );
            header( 'Content-Type: application/json; charset=utf-8' );
            echo wp_json_encode( $res );
            exit;
        }
        if ( '/api/payment-methods' === $uri && 'GET' === $_SERVER['REQUEST_METHOD'] ) {
            $payload = $this->payments_manager
                ? $this->payments_manager->get_public_methods_payload()
                : array( 'enabled' => false, 'currency' => 'PEN', 'igvRate' => 0.18, 'methods' => array() );
            status_header( 200 );
            nocache_headers();
            header( 'Content-Type: application/json; charset=utf-8' );
            echo wp_json_encode( $payload );
            exit;
        }
        if ( '/api/payments/verify-izipay' === $uri && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
            $raw  = file_get_contents( 'php://input' );
            $data = json_decode( $raw, true );
            $kr_a = is_array( $data ) ? (string) ( $data['krAnswer'] ?? ( $data['kr-answer'] ?? '' ) ) : '';
            $kr_h = is_array( $data ) ? (string) ( $data['krHash'] ?? ( $data['kr-hash'] ?? '' ) ) : '';
            $res  = $this->payments_manager
                ? $this->payments_manager->process_izipay_answer( $kr_a, $kr_h )
                : array( 'status' => 503, 'body' => array( 'error' => 'Módulo de pagos no disponible.' ) );
            status_header( $res['status'] );
            nocache_headers();
            header( 'Content-Type: application/json; charset=utf-8' );
            echo wp_json_encode( $res['body'] );
            exit;
        }
        if ( '/api/payments/verify-culqi' === $uri && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
            $raw  = file_get_contents( 'php://input' );
            $data = json_decode( $raw, true );
            $res  = $this->payments_manager
                ? $this->payments_manager->process_culqi_verification( is_array( $data ) ? $data : array() )
                : array( 'status' => 503, 'body' => array( 'error' => 'Módulo de pagos no disponible.' ) );
            status_header( $res['status'] );
            nocache_headers();
            header( 'Content-Type: application/json; charset=utf-8' );
            echo wp_json_encode( $res['body'] );
            exit;
        }
        if ( '/api/orders/status' === $uri && 'GET' === $_SERVER['REQUEST_METHOD'] ) {
            $oid  = isset( $_GET['orderId'] ) ? absint( $_GET['orderId'] ) : 0;
            $okey = isset( $_GET['orderKey'] ) ? sanitize_text_field( wp_unslash( $_GET['orderKey'] ) ) : '';
            $ord  = function_exists( 'wc_get_order' ) ? wc_get_order( $oid ) : false;
            if ( ! $ord || '' === $okey || ! hash_equals( $ord->get_order_key(), $okey ) ) {
                status_header( 404 );
                header( 'Content-Type: application/json; charset=utf-8' );
                echo wp_json_encode( array( 'error' => 'Pedido no encontrado.' ) );
                exit;
            }
            status_header( 200 );
            nocache_headers();
            header( 'Content-Type: application/json; charset=utf-8' );
            echo wp_json_encode( array( 'success' => true, 'summary' => Bassfit_Payments_Manager::build_order_summary( $ord ) ) );
            exit;
        }
    }

    public function handle_reclamacion_submission( WP_REST_Request $request ) {
        $data = $request->get_json_params();
        $res  = $this->process_reclamacion_data( is_array( $data ) ? $data : array() );
        return new WP_REST_Response( $res['body'], $res['status'] );
    }

    public function process_reclamacion_data( array $data ) {
        if ( ! empty( $data['website'] ) ) {
            return array(
                'status' => 400,
                'body'   => array( 'error' => 'Solicitud inválida.' ),
            );
        }

        $ip      = $this->get_wp_login_client_ip();
        $rec_key = 'bf_rec_ip_' . md5( $ip );
        $rec_cnt = (int) get_transient( $rec_key );
        if ( $rec_cnt >= 3 ) {
            return array(
                'status' => 429,
                'body'   => array( 'error' => 'Has enviado demasiadas solicitudes recientemente. Espera unos minutos antes de reintentar.' ),
            );
        }

        $nombre          = sanitize_text_field( $data['nombre'] ?? '' );
        $tipo_doc        = sanitize_text_field( $data['tipoDoc'] ?? 'DNI' );
        $num_doc         = sanitize_text_field( $data['numDoc'] ?? '' );
        $telefono        = sanitize_text_field( $data['telefono'] ?? '' );
        $email           = sanitize_email( $data['email'] ?? '' );
        $direccion       = sanitize_text_field( $data['direccion'] ?? '' );
        $tipo_bien       = sanitize_text_field( $data['tipoBien'] ?? 'producto' );
        $monto           = sanitize_text_field( $data['monto'] ?? '' );
        $descripcion_bien= sanitize_text_field( $data['descripcionBien'] ?? '' );
        $tipo_reclamo    = sanitize_text_field( $data['tipoReclamo'] ?? 'reclamo' );
        $detalle         = sanitize_textarea_field( $data['detalle'] ?? '' );
        $pedido          = sanitize_textarea_field( $data['pedido'] ?? '' );
        $fecha           = current_time( 'd/m/Y H:i' );

        if ( empty( $nombre ) || empty( $num_doc ) || empty( $email ) || empty( $detalle ) ) {
            return array(
                'status' => 400,
                'body'   => array( 'error' => 'Datos incompletos. Nombre, documento, email y detalle son obligatorios.' ),
            );
        }

        if ( ! is_email( $email ) ) {
            return array(
                'status' => 400,
                'body'   => array( 'error' => 'El correo electrónico ingresado no es válido.' ),
            );
        }

        set_transient( $rec_key, $rec_cnt + 1, HOUR_IN_SECONDS );

        // Numeración correlativa oficial en WordPress (sin duplicados)
        $year    = gmdate( 'Y' );
        $seq_key = 'bassfit_reclamo_seq_' . $year;
        $seq     = (int) get_option( $seq_key, 0 ) + 1;
        update_option( $seq_key, $seq, false );
        $prefijo = ( 'queja' === strtolower( $tipo_reclamo ) ) ? 'QUE' : 'REC';
        $codigo  = sprintf( '%s-%s-%06d', $prefijo, $year, $seq );

        // 1. Guardar en WordPress Admin (Custom Post Type: bassfit_reclamo)
        $post_id = wp_insert_post( array(
            'post_type'   => 'bassfit_reclamo',
            'post_title'  => $codigo . ' — ' . $nombre,
            'post_status' => 'publish',
        ) );

        if ( $post_id && ! is_wp_error( $post_id ) ) {
            update_post_meta( $post_id, '_reclamo_codigo', $codigo );
            update_post_meta( $post_id, '_reclamo_fecha', $fecha );
            update_post_meta( $post_id, '_reclamo_nombre', $nombre );
            update_post_meta( $post_id, '_reclamo_tipo_doc', $tipo_doc );
            update_post_meta( $post_id, '_reclamo_num_doc', $num_doc );
            update_post_meta( $post_id, '_reclamo_telefono', $telefono );
            update_post_meta( $post_id, '_reclamo_email', $email );
            update_post_meta( $post_id, '_reclamo_direccion', $direccion );
            update_post_meta( $post_id, '_reclamo_tipo_bien', $tipo_bien );
            update_post_meta( $post_id, '_reclamo_monto', $monto );
            update_post_meta( $post_id, '_reclamo_descripcion_bien', $descripcion_bien );
            update_post_meta( $post_id, '_reclamo_tipo_reclamo', $tipo_reclamo );
            update_post_meta( $post_id, '_reclamo_detalle', $detalle );
            update_post_meta( $post_id, '_reclamo_pedido', $pedido );
            update_post_meta( $post_id, '_reclamo_estado', 'PENDIENTE DE RESPUESTA (15 DÍAS HÁBILES)' );
        }

        // 2. Respaldo en archivo JSON privado (Custodia INDECOPI 2 años)
        $upload_dir = wp_upload_dir();
        $priv_dir   = trailingslashit( $upload_dir['basedir'] ) . 'bassfit-private';
        if ( ! file_exists( $priv_dir ) ) {
            wp_mkdir_p( $priv_dir );
        }
        $htaccess_rules = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n";
        if ( ! file_exists( $priv_dir . '/.htaccess' ) || false === strpos( (string) @file_get_contents( $priv_dir . '/.htaccess' ), 'Require all denied' ) ) {
            @file_put_contents( $priv_dir . '/.htaccess', $htaccess_rules, LOCK_EX );
        }
        if ( ! file_exists( $priv_dir . '/index.php' ) ) {
            @file_put_contents( $priv_dir . '/index.php', "<?php\n// Silence is golden.\n", LOCK_EX );
        }
        $audit_file = $priv_dir . '/reclamaciones-audit.json';
        $existing   = file_exists( $audit_file ) ? json_decode( file_get_contents( $audit_file ), true ) : array();
        if ( ! is_array( $existing ) ) {
            $existing = array();
        }
        $existing[] = array(
            'codigo'          => $codigo,
            'fecha'           => $fecha,
            'nombre'          => $nombre,
            'tipoDoc'         => $tipo_doc,
            'numDoc'          => $num_doc,
            'telefono'        => $telefono,
            'email'           => $email,
            'direccion'       => $direccion,
            'tipoBien'        => $tipo_bien,
            'monto'           => $monto,
            'descripcionBien' => $descripcion_bien,
            'tipoReclamo'     => $tipo_reclamo,
            'detalle'         => $detalle,
            'pedido'          => $pedido,
        );
        file_put_contents( $audit_file, wp_json_encode( $existing, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ), LOCK_EX );

        // 3. Envío de correo de constancia al consumidor y al administrador
        $subject = str_replace( array( "\r", "\n" ), '', '[BASSFIT PERÚ] Constancia de Hoja de Reclamación Virtual N° ' . $codigo );
        $message = "CONSTANCIA OFICIAL DE HOJA DE RECLAMACIÓN VIRTUAL - BASSFIT PERÚ\n"
                 . "================================================================\n"
                 . "Proveedor: BassFit S.A.C. | RUC: 20615866459\n"
                 . "Domicilio Fiscal: Jr. Apolo Nro. 308, Dpto. 201, Santiago de Surco, Lima\n"
                 . "Código Oficial: {$codigo}\n"
                 . "Fecha y Hora: {$fecha}\n"
                 . "Consumidor: {$nombre} ({$tipo_doc}: {$num_doc})\n"
                 . "Teléfono: {$telefono} | Email: {$email}\n"
                 . "Domicilio: {$direccion}\n"
                 . "Bien Contratado: {$tipo_bien} - {$descripcion_bien} (Monto: S/ {$monto})\n"
                 . "Tipo: " . strtoupper( $tipo_reclamo ) . "\n"
                 . "Detalle: {$detalle}\n"
                 . "Pedido: {$pedido}\n\n"
                 . "Plazo legal de respuesta: Máximo 15 días hábiles conforme a la Ley N° 31435 (INDECOPI).\n";
        $admin_email = get_option( 'admin_email' );
        @wp_mail( array( $email, $admin_email ), $subject, $message );

        return array(
            'status' => 200,
            'body'   => array(
                'success' => true,
                'codigo'  => $codigo,
                'fecha'   => $fecha,
                'postId'  => $post_id,
                'message' => 'Hoja de Reclamación registrada oficialmente en el sistema de Bassfit Perú.',
            ),
        );
    }

    public function handle_checkout_submission( WP_REST_Request $request ) {
        $data = $request->get_json_params();
        $res  = $this->process_checkout_data( is_array( $data ) ? $data : array() );
        return new WP_REST_Response( $res['body'], $res['status'] );
    }

    public function process_checkout_data( array $data ) {
        // Inventario centralizado: validación de stock con bloqueo anti-sobreventa (mu-plugin bassfit-inventory.php).
        if ( class_exists( 'Bassfit_Inventory' ) ) {
            $inv_res        = Bassfit_Inventory::process_checkout( $data, array( $this, 'is_consultative_product' ) );
            $payment_method = sanitize_key( $data['paymentMethod'] ?? 'whatsapp' );

            if ( 200 === (int) ( $inv_res['status'] ?? 0 ) && ! empty( $inv_res['body']['orderId'] ) && $this->payments_manager ) {
                $order = wc_get_order( (int) $inv_res['body']['orderId'] );
                if ( $order ) {
                    $payment_res = $this->payments_manager->attach_payment_to_order( $order, $payment_method );
                    if ( is_wp_error( $payment_res ) ) {
                        $err_data = $payment_res->get_error_data();
                        $order->update_status( 'cancelled', 'Cancelado al fallar inicio de pasarela: ' . $payment_res->get_error_message() );
                        return array(
                            'status' => is_array( $err_data ) && ! empty( $err_data['status'] ) ? (int) $err_data['status'] : 400,
                            'body'   => array( 'error' => $payment_res->get_error_message() ),
                        );
                    }
                    $inv_res['body']['payment'] = $payment_res;
                }
            }
            return $inv_res;
        }

        if ( ! function_exists( 'wc_create_order' ) ) {
            return array(
                'status' => 503,
                'body'   => array( 'error' => 'WooCommerce no está activo.' ),
            );
        }

        $items = isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array();
        if ( empty( $items ) ) {
            return array(
                'status' => 400,
                'body'   => array( 'error' => 'El carrito está vacío.' ),
            );
        }

        $order = wc_create_order();
        foreach ( $items as $item ) {
            $wc_id = 0;
            if ( ! empty( $item['sku'] ) ) {
                $wc_id = wc_get_product_id_by_sku( sanitize_text_field( $item['sku'] ) );
            }
            if ( ! $wc_id && ! empty( $item['wcId'] ) ) {
                $candidate = intval( $item['wcId'] );
                if ( wc_get_product( $candidate ) ) {
                    $wc_id = $candidate;
                }
            }
            $qty = isset( $item['quantity'] ) ? max( 1, intval( $item['quantity'] ) ) : 1;
            if ( $wc_id > 0 ) {
                if ( $this->is_consultative_product( $wc_id ) ) {
                    $order->delete( true );
                    return array(
                        'status' => 403,
                        'body'   => array(
                            'error' => 'Uno de los productos seleccionados requiere Venta Consultiva vía WhatsApp.',
                        ),
                    );
                }
                $product = wc_get_product( $wc_id );
                if ( $product ) {
                    $order->add_product( $product, $qty );
                }
            }
        }

        if ( ! empty( $data['customer'] ) && is_array( $data['customer'] ) ) {
            $c = $data['customer'];
            $order->set_billing_first_name( sanitize_text_field( $c['fullName'] ?? '' ) );
            $order->set_billing_email( sanitize_email( $c['email'] ?? '' ) );
            $order->set_billing_phone( sanitize_text_field( $c['phone'] ?? '' ) );
            $order->set_billing_address_1( sanitize_text_field( $c['address'] ?? '' ) );
            $order->set_billing_city( sanitize_text_field( $c['city'] ?? 'Lima' ) );
            $order->set_billing_country( 'PE' );
        }

        $order->calculate_totals();

        $payment_method = sanitize_key( $data['paymentMethod'] ?? 'whatsapp' );
        if ( $this->payments_manager && 'whatsapp' !== $payment_method ) {
            $payment_res = $this->payments_manager->attach_payment_to_order( $order, $payment_method );
            if ( is_wp_error( $payment_res ) ) {
                $err_data = $payment_res->get_error_data();
                $order->delete( true );
                return array(
                    'status' => is_array( $err_data ) && ! empty( $err_data['status'] ) ? (int) $err_data['status'] : 400,
                    'body'   => array( 'error' => $payment_res->get_error_message() ),
                );
            }
            return array(
                'status' => 200,
                'body'   => array(
                    'success' => true,
                    'orderId' => $order->get_id(),
                    'total'   => $order->get_total(),
                    'payment' => $payment_res,
                ),
            );
        }

        $order->update_status( 'pending', 'Pedido creado desde la plataforma web Bassfit Perú.' );

        return array(
            'status' => 200,
            'body'   => array(
                'success' => true,
                'orderId' => $order->get_id(),
                'total'   => $order->get_total(),
            ),
        );
    }

    public function handle_catalog_request() {
        if ( isset( $_GET['purge'] ) || ! get_option( 'bassfit_hcdn_purged_v1' ) ) {
            update_option( 'bassfit_hcdn_purged_v1', '1' );
            $this->purge_hostinger_and_litespeed_cache();
        }
        return new WP_REST_Response( $this->get_public_catalog_data(), 200 );
    }

    public function get_public_catalog_data() {
        if ( ! function_exists( 'wc_get_products' ) ) {
            return array( 'products' => array() );
        }
        $wc_products = wc_get_products( array(
            'status' => 'publish',
            'limit'  => 100,
        ) );
        $list = array();
        foreach ( $wc_products as $p ) {
            $pid      = $p->get_id();
            $all_imgs = array();
            $main_id  = (int) $p->get_image_id();
            if ( $main_id ) {
                $u = (string) wp_get_attachment_url( $main_id );
                if ( '' !== $u ) {
                    $all_imgs[] = $u;
                }
            }
            $gallery_ids = $p->get_gallery_image_ids();
            if ( ! empty( $gallery_ids ) && is_array( $gallery_ids ) ) {
                foreach ( $gallery_ids as $gid ) {
                    $gu = (string) wp_get_attachment_url( (int) $gid );
                    if ( '' !== $gu && ! in_array( $gu, $all_imgs, true ) ) {
                        $all_imgs[] = $gu;
                    }
                }
            }
            if ( empty( $all_imgs ) ) {
                $raw_desc = (string) $p->get_description() . ' ' . (string) $p->get_short_description();
                if ( preg_match_all( '/wp-image-(\d+)/i', $raw_desc, $m_ids ) && ! empty( $m_ids[1] ) ) {
                    foreach ( $m_ids[1] as $mid ) {
                        $du = (string) wp_get_attachment_url( (int) $mid );
                        if ( '' !== $du && ! in_array( $du, $all_imgs, true ) ) {
                            $all_imgs[] = $du;
                        }
                    }
                } elseif ( preg_match_all( '/<img[^>]+src=["\']([^"\']+)["\']/i', $raw_desc, $m_srcs ) && ! empty( $m_srcs[1] ) ) {
                    foreach ( $m_srcs[1] as $ms ) {
                        $du = esc_url_raw( $ms );
                        if ( '' !== $du && ! in_array( $du, $all_imgs, true ) ) {
                            $all_imgs[] = $du;
                        }
                    }
                }
            }
            $img_url = ! empty( $all_imgs ) ? $all_imgs[0] : 'images/brand/logo-bassfit-oficial.jpg';
            $terms = get_the_terms( $pid, 'product_cat' );
            $cat_slug = 'entrenamiento-fuerza';
            $cat_label = 'Implementos Bassfit';
            if ( ! empty( $terms ) && ! is_wp_error( $terms ) ) {
                foreach ( $terms as $term ) {
                    if ( 'uncategorized' !== $term->slug && 'sin-categorizar' !== $term->slug ) {
                        $cat_slug  = $term->slug;
                        $cat_label = html_entity_decode( (string) $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
                        break;
                    }
                }
            }
            $short_desc = wp_strip_all_tags( $p->get_short_description() ? $p->get_short_description() : $p->get_description() );
            $avail = class_exists( 'Bassfit_Inventory' ) ? Bassfit_Inventory::availability( $p ) : null;
            $list[] = array(
                'wcId'             => $pid,
                'frontendId'       => (string) get_post_meta( $pid, '_bassfit_frontend_id', true ),
                'sku'              => $p->get_sku(),
                'name'             => $p->get_name(),
                'slug'             => $p->get_slug(),
                'price'            => (float) $p->get_price(),
                'regularPrice'     => (float) $p->get_regular_price(),
                'stock'            => $p->managing_stock() && null !== $p->get_stock_quantity() ? (int) $p->get_stock_quantity() : null,
                'stockStatus'      => $p->get_stock_status(),
                'manageStock'      => (bool) $p->managing_stock(),
                'availability'     => $avail ? $avail['key'] : null,
                'availabilityLabel'=> $avail ? $avail['label'] : null,
                'purchasable'      => $avail ? (bool) $avail['purchasable'] : null,
                'lowStockThreshold'=> $avail ? (int) $avail['threshold'] : null,
                'saleMode'         => $this->is_consultative_product( $pid ) ? 'consultative_whatsapp' : 'direct_cart',
                'featured'         => (bool) $p->is_featured(),
                'videoUrl'         => (string) get_post_meta( $pid, '_bassfit_intro_video_url', true ),
                'imageUrl'         => $img_url ? $img_url : 'images/brand/logo-bassfit-oficial.jpg',
                'images'           => ! empty( $all_imgs ) ? $all_imgs : array(),
                'shortDescription' => $short_desc ? $short_desc : 'Implemento oficial del catálogo Bassfit Perú.',
                'categorySlug'     => $cat_slug,
                'categoryLabel'    => $cat_label,
            );
        }
        $main_video = (string) get_option( 'bassfit_main_routine_video_url', '' );
        $media_videos = get_posts( array(
            'post_type'      => 'attachment',
            'post_mime_type' => 'video',
            'posts_per_page' => 10,
            'post_status'    => 'inherit',
            'orderby'        => 'date',
            'order'          => 'DESC',
        ) );
        $uploaded_videos = array();
        foreach ( $media_videos as $mv ) {
            $v_url = wp_get_attachment_url( $mv->ID );
            if ( $v_url ) {
                $uploaded_videos[] = array(
                    'id'    => $mv->ID,
                    'title' => $mv->post_title,
                    'url'   => $v_url,
                );
            }
        }
        if ( empty( $main_video ) && ! empty( $uploaded_videos ) ) {
            $main_video = $uploaded_videos[0]['url'];
        }

        $wp_posts = get_posts( array(
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'posts_per_page' => 25,
            'orderby'        => 'date',
            'order'          => 'DESC',
        ) );
        $posts_list = array();
        foreach ( $wp_posts as $wp_p ) {
            $cats = get_the_category( $wp_p->ID );
            $cat_name = ( ! empty( $cats ) && isset( $cats[0]->name ) && 'Uncategorized' !== $cats[0]->name && 'Sin categoría' !== $cats[0]->name )
                ? $cats[0]->name
                : 'Entrenamiento & Técnica';
            $plain_body = trim( wp_strip_all_tags( $wp_p->post_content ) );
            $excerpt    = ! empty( $wp_p->post_excerpt )
                ? wp_strip_all_tags( $wp_p->post_excerpt )
                : wp_trim_words( $plain_body, 28, '...' );
            $r_time     = (int) get_post_meta( $wp_p->ID, '_bassfit_reading_time', true ) ?: 4;
            $posts_list[] = array(
                'id'             => 'wp-post-' . $wp_p->ID,
                'slug'           => $wp_p->post_name,
                'title'          => $wp_p->post_title,
                'pillarCategory' => $cat_name,
                'readingTime'    => $r_time . ' min de lectura',
                'seoExcerpt'     => $excerpt,
                'bodyText'       => $plain_body,
                'videoUrl'       => (string) get_post_meta( $wp_p->ID, '_bassfit_intro_video_url', true ),
            );
        }

        $wp_events = array();
        $act_posts = get_posts( array(
            'post_type'      => 'bassfit_actividad',
            'post_status'    => 'publish',
            'posts_per_page' => 30,
        ) );
        foreach ( $act_posts as $ap ) {
            $thumb = get_the_post_thumbnail_url( $ap->ID, 'large' );
            $fb    = (string) get_post_meta( $ap->ID, '_bf_act_image_fallback', true );
            $mod   = get_post_meta( $ap->ID, '_bf_act_modality', true ) ?: 'Presencial';
            $wp_events[] = array(
                'id'          => 'wp-evt-' . $ap->ID,
                'title'       => $ap->post_title,
                'category'    => get_post_meta( $ap->ID, '_bf_act_category', true ) ?: 'Entrenamientos especiales',
                'modality'    => $mod,
                'date'        => get_post_meta( $ap->ID, '_bf_act_date', true ) ?: 'Próximamente',
                'time'        => get_post_meta( $ap->ID, '_bf_act_time', true ) ?: 'Por confirmar',
                'location'    => get_post_meta( $ap->ID, '_bf_act_location', true ) ?: 'Lima, Perú',
                'isVirtual'   => ( 'Online' === $mod ),
                'description' => wp_strip_all_tags( $ap->post_content ),
                'instructor'  => get_post_meta( $ap->ID, '_bf_act_instructor', true ) ?: 'Head Coach Bassfit',
                'price'       => get_post_meta( $ap->ID, '_bf_act_price', true ) ?: 'Gratuito para Clientes Bassfit',
                'image'       => $thumb ? $thumb : ( $fb ?: 'images/hero_banner_tecnica.jpg' ),
                'featured'    => true,
            );
        }

        $wp_tutorials = array();
        $apr_posts    = get_posts( array(
            'post_type'      => 'bassfit_aprende',
            'post_status'    => 'publish',
            'posts_per_page' => 30,
        ) );
        foreach ( $apr_posts as $tp ) {
            $thumb = get_the_post_thumbnail_url( $tp->ID, 'large' );
            $fb    = (string) get_post_meta( $tp->ID, '_bf_apr_image_fallback', true );
            $wp_tutorials[] = array(
                'id'          => 'wp-tut-' . $tp->ID,
                'slug'        => $tp->post_name ?: ( 'tutorial-' . $tp->ID ),
                'title'       => $tp->post_title,
                'category'    => get_post_meta( $tp->ID, '_bf_apr_category', true ) ?: 'Entrenamiento & Técnica',
                'duration'    => get_post_meta( $tp->ID, '_bf_apr_duration', true ) ?: '05:00 min',
                'image'       => $thumb ? $thumb : ( $fb ?: 'images/mockup_vlog_hd.jpg' ),
                'description' => wp_strip_all_tags( $tp->post_content ),
                'badge'       => 'TUTORIAL BASSFIT',
                'coachName'   => 'Head Coach Bassfit',
                'coachRole'   => 'Especialista Bassfit Perú',
                'videoUrl'    => (string) get_post_meta( $tp->ID, '_bf_apr_video_url', true ),
                'keySteps'    => array( 'Sigue las indicaciones del coach paso a paso.' ),
            );
        }

        return array(
            'updatedAt'           => current_time( 'mysql' ),
            'count'               => count( $list ),
            'mainRoutineVideoUrl' => $main_video,
            'uploadedVideos'      => $uploaded_videos,
            'posts'               => $posts_list,
            'events'              => $wp_events,
            'eventsSynced'        => (bool) get_option( 'bassfit_seeded_noticias_v1' ),
            'tutorials'           => $wp_tutorials,
            'tutorialsSynced'     => (bool) get_option( 'bassfit_seeded_noticias_v1' ),
            'products'            => $list,
        );
    }

    public function disable_comments_globally() {
        remove_post_type_support( 'post', 'comments' );
        remove_post_type_support( 'post', 'trackbacks' );
        remove_post_type_support( 'page', 'comments' );
    }

    public function sanitize_evergreen_post_rest_response( $response, $post, $request ) {
        if ( isset( $response->data['date'] ) ) {
            $response->data['evergreen_mode'] = true;
            $response->data['comment_status'] = 'closed';
        }
        return $response;
    }

    /**
     * Permite subir cualquier formato web moderno (WebP, PNG, JPG, GIF, AVIF) sin errores de permisos.
     */
    public function allow_all_web_image_mimes( $mimes ) {
        $mimes['webp'] = 'image/webp';
        $mimes['avif'] = 'image/avif';
        $mimes['heic'] = 'image/heic';
        $mimes['heif'] = 'image/heif';
        $mimes['bmp']  = 'image/bmp';
        return $mimes;
    }

    public function fix_modern_image_filetype_check( $data, $file, $filename, $mimes ) {
        if ( ! empty( $data['ext'] ) && ! empty( $data['type'] ) ) {
            return $data;
        }
        $ext = strtolower( pathinfo( (string) $filename, PATHINFO_EXTENSION ) );
        $map = array(
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            'heic' => 'image/heic',
            'heif' => 'image/heif',
            'bmp'  => 'image/bmp',
        );
        if ( isset( $map[ $ext ] ) ) {
            $data['ext']  = $ext;
            $data['type'] = $map[ $ext ];
        }
        return $data;
    }

    /**
     * Ajusta automáticamente tamaño, peso y rotación EXIF de cualquier foto subida en WordPress
     * manteniendo 100% la proporción original (sin recortes).
     */
    public function auto_normalize_uploaded_image( $upload ) {
        if ( empty( $upload['file'] ) || empty( $upload['type'] ) || ! empty( $upload['error'] ) ) {
            return $upload;
        }
        $supported_types = array( 'image/jpeg', 'image/png', 'image/webp' );
        if ( ! in_array( strtolower( (string) $upload['type'] ), $supported_types, true ) ) {
            return $upload;
        }

        $file_path = $upload['file'];
        if ( ! file_exists( $file_path ) ) {
            return $upload;
        }

        try {
            $editor = wp_get_image_editor( $file_path );
            if ( is_wp_error( $editor ) ) {
                return $upload;
            }

            if ( method_exists( $editor, 'maybe_exif_rotate' ) ) {
                $editor->maybe_exif_rotate();
            }

            $size    = $editor->get_size();
            $max_dim = 1400;
            if ( is_array( $size ) && ( (int) $size['width'] > $max_dim || (int) $size['height'] > $max_dim ) ) {
                $editor->resize( $max_dim, $max_dim, false );
            }

            $editor->set_quality( 85 );
            $saved = $editor->save( $file_path );
            if ( ! is_wp_error( $saved ) && ! empty( $saved['path'] ) ) {
                $upload['file'] = $saved['path'];
                if ( ! empty( $saved['mime-type'] ) ) {
                    $upload['type'] = $saved['mime-type'];
                }
            }
        } catch ( \Throwable $e ) {
            return $upload;
        }

        return $upload;
    }

    /**
     * Obtiene la IP del cliente de forma segura para control de intentos en wp-login.php.
     */
    private function get_wp_login_client_ip() {
        $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
        if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
            return $ip;
        }
        return '0.0.0.0';
    }

    /**
     * Bloquea temporalmente (15 min) tras 5 intentos fallidos en wp-login.php por IP o usuario.
     */
    public function check_wp_login_brute_force( $user, $username, $password ) {
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
            return $user;
        }
        if ( '' === (string) $username && '' === (string) $password ) {
            return $user;
        }

        $ip       = $this->get_wp_login_client_ip();
        $key_ip   = 'bf_wp_ip_' . md5( $ip );
        $attempts = (int) get_transient( $key_ip );

        $user_attempts = 0;
        $norm_user     = strtolower( trim( (string) $username ) );
        if ( '' !== $norm_user ) {
            $user_attempts = (int) get_transient( 'bf_wp_usr_' . md5( $norm_user ) );
        }

        if ( $attempts >= 5 || $user_attempts >= 5 ) {
            return new WP_Error(
                'bassfit_login_locked',
                'Demasiados intentos fallidos. Por seguridad, espera 15 minutos antes de volver a intentarlo.'
            );
        }

        return $user;
    }

    /**
     * Registra cada intento fallido en wp-login.php durante una ventana de 15 minutos.
     */
    public function record_wp_login_failure( $username, $error = null ) {
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
            return;
        }
        if ( $error instanceof WP_Error && 'bassfit_login_locked' === $error->get_error_code() ) {
            return;
        }

        $ttl    = 15 * MINUTE_IN_SECONDS;
        $ip     = $this->get_wp_login_client_ip();
        $key_ip = 'bf_wp_ip_' . md5( $ip );
        set_transient( $key_ip, ( (int) get_transient( $key_ip ) ) + 1, $ttl );

        $norm_user = strtolower( trim( (string) $username ) );
        if ( '' !== $norm_user ) {
            $key_usr = 'bf_wp_usr_' . md5( $norm_user );
            set_transient( $key_usr, ( (int) get_transient( $key_usr ) ) + 1, $ttl );
        }
    }

    /**
     * Limpia los contadores de intentos fallidos cuando el inicio de sesión es exitoso.
     */
    public function clear_wp_login_failures( $user_login, $user = null ) {
        $ip = $this->get_wp_login_client_ip();
        delete_transient( 'bf_wp_ip_' . md5( $ip ) );

        $norm_user = strtolower( trim( (string) $user_login ) );
        if ( '' !== $norm_user ) {
            delete_transient( 'bf_wp_usr_' . md5( $norm_user ) );
        }
        if ( $user instanceof WP_User && ! empty( $user->user_email ) ) {
            delete_transient( 'bf_wp_usr_' . md5( strtolower( trim( $user->user_email ) ) ) );
        }
    }

    /**
     * Oculta mensajes que revelen si el usuario o la contraseña son incorrectos.
     */
    public function sanitize_wp_login_errors( $errors, $redirect_to = '' ) {
        if ( ! ( $errors instanceof WP_Error ) ) {
            return $errors;
        }
        $code = $errors->get_error_code();
        if ( in_array( $code, array( 'invalid_username', 'invalid_email', 'incorrect_password' ), true ) ) {
            return new WP_Error(
                'bassfit_invalid_login',
                'Usuario o contraseña incorrectos. Verifica tus datos e inténtalo nuevamente.'
            );
        }
        return $errors;
    }
}

new Bassfit_Headless_Engine();

endif;
