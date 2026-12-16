<?php
/**
 * Plugin Name: DoIT Abandoned Carts
 * Description: Opt-in manual cart recovery for WooCommerce classic checkout.
 * Version: 0.1.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Author: DO IT
 */
defined('ABSPATH') || exit;
final class DoIT_AC {
    const VERSION = '0.1.0';
    static function table() { global $wpdb; return $wpdb->prefix . 'doit_abandoned_carts'; }
    static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $t = self::table();
        dbDelta("CREATE TABLE $t (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            session_hash char(64) NOT NULL,
            email varchar(190) NOT NULL,
            items longtext NOT NULL,
            total decimal(18,4) NOT NULL DEFAULT 0,
            currency varchar(8) NOT NULL,
            touched bigint unsigned NOT NULL,
            state varchar(20) NOT NULL DEFAULT 'active',
            token_hash char(64) DEFAULT NULL,
            expires bigint unsigned NOT NULL DEFAULT 0,
            coupon_id bigint unsigned NOT NULL DEFAULT 0,
            order_id bigint unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY session_hash (session_hash),
            KEY state_touched (state,touched),
            KEY email (email)
        ) " . $wpdb->get_charset_collate() . ";");
        if (!wp_next_scheduled('doit_ac_cleanup')) wp_schedule_event(time()+3600,'daily','doit_ac_cleanup');
    }
    static function boot() {
        if (!class_exists('WooCommerce')) return;
        add_action('woocommerce_after_checkout_billing_form',[self::class,'consent']);
        add_action('wp_enqueue_scripts',[self::class,'assets']);
        add_action('wp_ajax_doit_ac_track',[self::class,'track']);
        add_action('wp_ajax_nopriv_doit_ac_track',[self::class,'track']);
        add_action('woocommerce_checkout_order_created',[self::class,'ordered']);
        add_action('woocommerce_store_api_checkout_order_processed',[self::class,'ordered']);
        add_action('admin_menu',[self::class,'menu']);
        add_action('admin_post_doit_ac_send',[self::class,'send']);
        add_action('template_redirect',[self::class,'recover']);
        add_action('doit_ac_cleanup',[self::class,'cleanup']);
    }
    static function session_hash() {
        return WC()->session ? hash_hmac('sha256',(string) WC()->session->get_customer_id(),wp_salt('auth')) : '';
    }
    static function consent() {
        echo '<p class="form-row form-row-wide"><label><input type="checkbox" id="doit_ac_consent" value="1"> Надіслати мені нагадування, якщо я не завершу замовлення</label></p>';
    }
    static function assets() {
        if (!is_checkout() || is_order_received_page()) return;
        wp_enqueue_script('doit-ac',plugins_url('assets/checkout.js',__FILE__),['jquery'],self::VERSION,true);
        wp_localize_script('doit-ac','doitAC',['url'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('doit_ac_track')]);
    }
    static function track() {
        check_ajax_referer('doit_ac_track','nonce');
        global $wpdb;
        if (!WC()->session || !WC()->cart) wp_send_json_error();
        $hash=self::session_hash(); $t=self::table();
        if (!$hash) wp_send_json_error();
        $email=sanitize_email(wp_unslash($_POST['email'] ?? ''));
        $old=$wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE session_hash=%s",$hash));
        if (($_POST['consent'] ?? '') !== '1' || !is_email($email) || WC()->cart->is_empty()) {
            if ($old && in_array($old->state,['active','sent','failed'],true)) {
                if ($old->coupon_id) wp_trash_post($old->coupon_id);
                $wpdb->delete($t,['id'=>$old->id]);
            }
            wp_send_json_success();
        }
        if ($old && $old->state==='sent') wp_send_json_success();
        $items=[];
        foreach (WC()->cart->get_cart() as $item) {
            $items[]=['product_id'=>(int)$item['product_id'],'variation_id'=>(int)$item['variation_id'],'variation'=>$item['variation'],'quantity'=>(int)$item['quantity']];
        }
        $data=['session_hash'=>$hash,'email'=>$email,'items'=>wp_json_encode($items),'total'=>WC()->cart->get_total('edit'),'currency'=>get_woocommerce_currency(),'touched'=>time(),'state'=>'active','order_id'=>0];
        if ($old) {
            if ($old->state==='active') $wpdb->update($t,$data,['id'=>$old->id,'state'=>'active']);
        } else $wpdb->insert($t,$data);
        wp_send_json_success();
    }
    static function ordered($order) {
        global $wpdb;
        if (!is_a($order,'WC_Order')) return;
        $t=self::table();
        $hash=self::session_hash();
        if ($hash) $wpdb->query($wpdb->prepare("UPDATE $t SET state='ordered', order_id=%d WHERE session_hash=%s",$order->get_id(),$hash));
        if ($order->get_billing_email()) $wpdb->query($wpdb->prepare("UPDATE $t SET state='ordered',order_id=%d WHERE email=%s AND state IN ('active','sent','sending','failed')",$order->get_id(),$order->get_billing_email()));
    }
    static function existing_order($row) {
        return (bool) wc_get_orders(['billing_email'=>$row->email,'date_created'=>'>='.max(0,(int)$row->touched),'limit'=>1,'return'=>'ids','status'=>array_keys(wc_get_order_statuses())]);
    }
    static function menu() {
        add_submenu_page('woocommerce','Покинуті кошики','Покинуті кошики','manage_woocommerce','doit-ac',[self::class,'page']);
    }
    static function page() {
        if (!current_user_can('manage_woocommerce')) return;
        global $wpdb; $t=self::table();
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $t WHERE touched<=%d OR state<>'active' ORDER BY touched DESC LIMIT 200",time()-3600));
        echo '<div class="wrap"><h1>Покинуті кошики</h1><p>Лише ручна відправка. Знижка 50 одиниць валюти магазину, 48 годин.</p><table class="widefat striped"><thead><tr><th>Email</th><th>Товари</th><th>Сума</th><th>Активність</th><th>Статус</th><th>Дія</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $names=[]; foreach ((array)json_decode($row->items,true) as $item) {
                $p=wc_get_product($item['variation_id'] ?: $item['product_id']);
                $names[]=($p?$p->get_name():'#'.$item['product_id']).' × '.$item['quantity'];
            }
            echo '<tr><td>'.esc_html($row->email).'</td><td>'.esc_html(implode(', ',$names)).'</td><td>'.wp_kses_post(wc_price($row->total,['currency'=>$row->currency])).'</td><td>'.esc_html(wp_date('d.m.Y H:i',$row->touched)).'</td><td>'.esc_html($row->state).'</td><td>';
            if ($row->state==='active' && !self::existing_order($row)) {
                echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="doit_ac_send"><input type="hidden" name="id" value="'.(int)$row->id.'">';
                wp_nonce_field('doit_ac_send_'.$row->id);
                submit_button('Надіслати пропозицію','secondary','submit',false);
                echo '</form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    static function send() {
        if (!current_user_can('manage_woocommerce')) wp_die('Forbidden',403);
        $id=absint($_POST['id'] ?? 0); check_admin_referer('doit_ac_send_'.$id);
        global $wpdb; $t=self::table();
        $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id=%d",$id));
        if (!$row || $row->state!=='active' || $row->touched>time()-3600 || self::existing_order($row)) wp_die('Cart is not eligible.');
        if ($row->currency!=='UAH' || get_woocommerce_currency()!=='UAH') wp_die('MVP supports UAH only.');
        if (1!==$wpdb->update($t,['state'=>'sending'],['id'=>$id,'state'=>'active'])) wp_die('Already processed.');
        $coupon=null;
        try {
            $token=bin2hex(random_bytes(32)); $expiry=time()+48*3600;
            $coupon=new WC_Coupon();
            $coupon->set_code('doit-'.bin2hex(random_bytes(8)));
            $coupon->set_discount_type('fixed_cart'); $coupon->set_amount(50);
            $coupon->set_usage_limit(1); $coupon->set_usage_limit_per_user(1);
            $coupon->set_email_restrictions([$row->email]); $coupon->set_date_expires($expiry);
            $coupon->set_individual_use(true); $coupon->save();
            if (!$coupon->get_id()) throw new RuntimeException('Coupon creation failed');
            $updated=$wpdb->update($t,['token_hash'=>hash('sha256',$token),'expires'=>$expiry,'coupon_id'=>$coupon->get_id()],['id'=>$id,'state'=>'sending']);
            if ($updated!==1 || self::existing_order($row)) throw new RuntimeException('Cart no longer eligible');
            $link=add_query_arg('doit_ac_recover',$token,home_url('/'));
            $unsubscribe=add_query_arg('doit_ac_unsubscribe',$token,home_url('/'));
            $body="Вітаємо!\n\nВи не завершили оформлення замовлення. Ми підготували для вас знижку 50 грн на замовлення протягом 48 годин.\n\nПромокод: ".$coupon->get_code()."\nВідновити кошик: ".$link."\n\nВідмовитися від нагадування: ".$unsubscribe;
            if (!wp_mail($row->email,'Ваша покупка чекає на вас',$body)) throw new RuntimeException('Mail failed');
            $wpdb->update($t,['state'=>'sent'],['id'=>$id,'state'=>'sending']);
        } catch (Throwable $e) {
            if ($coupon && $coupon->get_id()) $coupon->delete(true);
            $wpdb->update($t,['state'=>'failed','token_hash'=>null,'coupon_id'=>0],['id'=>$id,'state'=>'sending']);
            wp_die('Sending failed. Check mail configuration and cart status.');
        }
        wp_safe_redirect(admin_url('admin.php?page=doit-ac')); exit;
    }
    static function recover() {
        $unsubscribe=isset($_GET['doit_ac_unsubscribe']);
        $key=$unsubscribe?'doit_ac_unsubscribe':'doit_ac_recover';
        if (!isset($_GET[$key])) return;
        nocache_headers(); header('Referrer-Policy: no-referrer');
        $token=sanitize_text_field(wp_unslash($_GET[$key]));
        if (!preg_match('/^[a-f0-9]{64}$/D',$token)) wp_die('Недійсне посилання.');
        global $wpdb; $t=self::table();
        $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE token_hash=%s",hash('sha256',$token)));
        if (!$row) wp_die('Недійсне посилання.');
        // GET only displays confirmation, avoiding mail-scanner side effects.
        if ($_SERVER['REQUEST_METHOD']!=='POST') {
            echo '<!doctype html><html lang="uk"><meta charset="utf-8"><title>Кошик</title><form method="post"><p>'.($unsubscribe?'Відмовитися від нагадування?':'Відновити збережений кошик? Поточний кошик буде замінено.').'</p><button type="submit">Підтвердити</button></form></html>'; exit;
        }
        if ($unsubscribe) {
            if ($row->coupon_id) wp_trash_post($row->coupon_id);
            $wpdb->delete($t,['id'=>$row->id]);
            wp_die('Нагадування вимкнено.');
        }
        if ($row->state!=='sent' || $row->expires<time() || self::existing_order($row)) wp_die('Посилання більше не діє.');
        if (!WC()->cart) wc_load_cart();
        $items=json_decode($row->items,true);
        if (!$items || !WC()->cart) wp_die('Кошик недоступний.');
        WC()->cart->empty_cart();
        foreach ($items as $item) {
            try { WC()->cart->add_to_cart($item['product_id'],$item['quantity'],$item['variation_id'],$item['variation']); } catch (Throwable $e) {}
        }
        if (WC()->cart->is_empty()) wp_die('Товари більше не доступні.');
        $coupon=new WC_Coupon($row->coupon_id);
        if ($coupon->get_id()) WC()->cart->apply_coupon($coupon->get_code());
        wp_safe_redirect(wc_get_checkout_url()); exit;
    }
    static function cleanup() {
        global $wpdb; $t=self::table();
        $rows=$wpdb->get_results($wpdb->prepare("SELECT id,coupon_id FROM $t WHERE touched<%d LIMIT 500",time()-30*DAY_IN_SECONDS));
        foreach ($rows as $row) {
            if ($row->coupon_id) wp_trash_post($row->coupon_id);
            $wpdb->delete($t,['id'=>$row->id]);
        }
    }
}
register_activation_hook(__FILE__,['DoIT_AC','install']);
register_deactivation_hook(__FILE__,function(){wp_clear_scheduled_hook('doit_ac_cleanup');});
add_action('plugins_loaded',['DoIT_AC','boot']);
add_action('before_woocommerce_init',function(){
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class))
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables',__FILE__,true);
});
