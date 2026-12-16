<?php
/**
 * Plugin Name: DoIT Abandoned Carts
 * Description: Opt-in manual cart recovery for WooCommerce classic checkout.
 * Version: 0.3.4
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Author: DO IT
 */
defined('ABSPATH') || exit;
final class DoIT_AC {
    const VERSION = '0.3.4';
    static function setting($key) {
        $defaults=['consent'=>0,'minutes'=>60,'discount'=>50,'hours'=>48,'days'=>30,'allow_without_consent'=>0];
        $options=(array)get_option('doit_ac_settings',[]);
        return isset($options[$key]) ? (int)$options[$key] : $defaults[$key];
    }
    static function sender($key) {
        $opts=(array)get_option('doit_ac_settings',[]);
        return (string)($opts[$key] ?? '');
    }
    static function email_template($key) {
        $defaults=['subject'=>'Ваша покупка чекає на вас','body'=>"Вітаємо!\n\nВи не завершили оформлення замовлення. Ми підготували для вас знижку {discount} грн протягом {hours} годин.\n\nПромокод: {coupon}\nВідновити кошик: {recovery_url}"];
        $opts=(array)get_option('doit_ac_settings',[]);
        return $opts[$key] ?? $defaults[$key];
    }
    static function message($code,$link,$unsubscribe,$preview=false) {
        $vars=['{discount}'=>self::setting('discount'),'{hours}'=>self::setting('hours')];
        $text=self::email_template('body');
        // Legacy plain-text templates included these lines; the HTML layout renders them separately.
        $text=preg_replace('/^[ \t]*(?:Промокод|Відновити кошик|Відмовитися від нагадувань)\s*:\s*\{(?:coupon|recovery_url|unsubscribe_url)\}[ \t]*$/mu','',$text);
        $text=strtr($text,$vars+['{coupon}'=>$code,'{recovery_url}'=>'','{unsubscribe_url}'=>'']);
        $brand=self::sender('from_name') ?: get_bloginfo('name');
        $brand=esc_html(wp_strip_all_tags($brand));
        $content=nl2br(esc_html(trim($text)),false);
        $button=$preview?'<span style="display:inline-block;padding:15px 28px;color:#fff;font-weight:bold">Завершити замовлення</span>':'<a href="'.esc_url($link).'" style="display:inline-block;padding:15px 28px;color:#fff;text-decoration:none;font-weight:bold">Завершити замовлення</a>';
        $footer=$preview?'Відмовитися від нагадувань':'<a href="'.esc_url($unsubscribe).'" style="color:#666;text-decoration:underline">Відмовитися від нагадувань</a>';
        $html='<!doctype html><html lang="uk"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"></head><body style="margin:0;padding:0;background:#f4f5f2;font-family:Arial,sans-serif;color:#242424"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f4f5f2"><tr><td align="center" style="padding:24px 12px"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;background:#fff;border:1px solid #e2e5dd"><tr><td align="center" style="padding:24px 20px;border-bottom:4px solid #668719;font-size:22px;font-weight:bold;color:#567414">'.$brand.'</td></tr><tr><td style="padding:28px 24px;font-size:16px;line-height:1.65">'.$content.'</td></tr><tr><td style="padding:0 24px 24px"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f0f4e7;border:1px solid #dce4cb"><tr><td align="center" style="padding:22px 12px"><div style="font-size:13px;color:#52613b">Ваш персональний промокод</div><div style="font-size:24px;font-weight:bold;letter-spacing:1px;margin:10px 0;word-break:break-all">'.esc_html($code).'</div><div style="font-size:15px">Знижка '.esc_html((string)self::setting('discount')).' грн · Діє '.esc_html((string)self::setting('hours')).' год.</div></td></tr></table></td></tr><tr><td align="center" style="padding:0 24px 28px"><table role="presentation" cellspacing="0" cellpadding="0"><tr><td bgcolor="#587b14" style="border-radius:4px">'.$button.'</td></tr></table></td></tr><tr><td style="padding:0 24px 28px;font-size:15px;line-height:1.6">З повагою,<br>'.$brand.'</td></tr><tr><td align="center" style="padding:18px 20px;background:#fafafa;border-top:1px solid #e5e5e5;font-size:12px;color:#666">'.$footer.'</td></tr></table></td></tr></table></body></html>';
        return [strtr(self::email_template('subject'),$vars),$html];
    }
    static function suppression_key($email) {
        return 'doit_ac_optout_'.hash_hmac('sha256',strtolower(trim($email)),wp_salt('auth'));
    }
    static function suppressed($email) { return (bool)get_option(self::suppression_key($email),false); }
    static function can_send($row) {
        return !self::suppressed($row->email) && (!empty($row->consented) || (!self::setting('consent') && self::setting('allow_without_consent')));
    }
    static function settings_page() {
        if (!current_user_can('manage_woocommerce')) return;
        if ($_SERVER['REQUEST_METHOD']==='POST') {
            check_admin_referer('doit_ac_settings');
            $opts=[];
            foreach (['consent','allow_without_consent'] as $k) $opts[$k]=empty($_POST[$k])?0:1;
            foreach (['minutes'=>[1,10080],'discount'=>[1,100000],'hours'=>[1,720],'days'=>[1,365]] as $k=>$bounds)
                $opts[$k]=max($bounds[0],min($bounds[1],absint($_POST[$k] ?? self::setting($k))));
            $opts['subject']=sanitize_text_field(wp_unslash($_POST['subject'] ?? self::email_template('subject')));
            $opts['body']=sanitize_textarea_field(wp_unslash($_POST['body'] ?? self::email_template('body')));
            $raw=trim(wp_unslash($_POST['from_email'] ?? ''));
            if ($raw!=='' && !is_email($raw)) wp_die('Введіть коректний email відправника.', '', ['back_link'=>true]);
            $opts['from_email']=sanitize_email($raw);
            $opts['from_name']=sanitize_text_field(wp_unslash($_POST['from_name'] ?? ''));
            update_option('doit_ac_settings',$opts,false);
            echo '<div class="notice notice-success"><p>Налаштування збережено.</p></div>';
        }
        echo '<div class="wrap"><h1>Налаштування покинутих кошиків</h1><form method="post">';
        wp_nonce_field('doit_ac_settings');
        foreach (['consent'=>'Показувати галочку згоди','allow_without_consent'=>'Дозволити ручне надсилання без галочки (лише за наявності законної підстави)'] as $k=>$label)
            echo '<p><label><input type="checkbox" name="'.esc_attr($k).'" value="1" '.checked(self::setting($k),1,false).'> '.esc_html($label).'</label></p>';
        foreach (['minutes'=>'Неактивність, хв','discount'=>'Знижка, грн','hours'=>'Дія купона, год','days'=>'Зберігання, днів'] as $k=>$label)
            echo '<p><label>'.esc_html($label).' <input type="number" min="1" name="'.esc_attr($k).'" value="'.self::setting($k).'"></label></p>';
        echo '<p>Лише ручне надсилання. Повідомте про обробку даних у політиці конфіденційності.</p>';
        echo '<h2>Відправник</h2><p><label>Email відправника<br><input type="email" class="regular-text" name="from_email" value="'.esc_attr(self::sender('from_email')).'"></label></p>';
        echo '<p><label>Ім’я відправника<br><input class="regular-text" name="from_name" value="'.esc_attr(self::sender('from_name')).'"></label></p><p>Якщо поля порожні, використовуються налаштування WordPress. Вказуйте лише адресу, дозволену вашим SMTP-сервісом. SMTP-плагін може перевизначити ці параметри.</p>';
        echo '<h2>Шаблон листа</h2><p><label>Тема<br><input class="regular-text" name="subject" value="'.esc_attr(self::email_template('subject')).'"></label></p>';
        echo '<p><label>Текст листа<br><textarea class="large-text" rows="12" name="body">'.esc_textarea(self::email_template('body')).'</textarea></label></p>';
        echo '<p>Змінні тексту: <code>{discount}</code>, <code>{hours}</code>. Блок промокоду, кнопка відновлення та посилання відписки додаються автоматично.</p>';
        submit_button(); echo '</form>';
        self::test_coupon_panel();
        echo '</div>';
    }
    static function create_coupon($email,$test=false) {
        if (!is_email($email) || get_woocommerce_currency()!=='UAH') throw new RuntimeException('Invalid email or currency.');
        $coupon=new WC_Coupon();
        $coupon->set_code(($test?'doit-test-':'doit-').bin2hex(random_bytes(8)));
        $coupon->set_discount_type('fixed_cart');
        $coupon->set_amount(self::setting('discount'));
        $coupon->set_usage_limit(1);
        $coupon->set_usage_limit_per_user(1);
        $coupon->set_email_restrictions([$email]);
        $coupon->set_date_expires(time()+self::setting('hours')*3600);
        $coupon->set_individual_use(true);
        if ($test) {
            $coupon->set_description('DoIT — тестовий купон, без надсилання листа');
            $coupon->update_meta_data('_doit_ac_test',1);
        }
        $coupon->save();
        if (!$coupon->get_id()) throw new RuntimeException('Coupon creation failed');
        return $coupon;
    }
    static function test_coupon_panel() {
        $id=(int)get_user_meta(get_current_user_id(),'doit_ac_test_coupon',true);
        $coupon=$id?new WC_Coupon($id):null;
        echo '<hr><h2>Тестування генерації промокоду</h2><p>Створює справжній одноразовий купон WooCommerce для вашого тестового email. Не надсилає листів, не змінює кошики та статистику. Використовуйте лише власну тестову адресу.</p>';
        if ($coupon && $coupon->get_id() && $coupon->get_meta('_doit_ac_test')) {
            $expiry=$coupon->get_date_expires();
            echo '<div class="notice notice-info inline"><p><strong>Код:</strong> <code>'.esc_html($coupon->get_code()).'</code> · ID: '.(int)$coupon->get_id().' · Знижка: '.esc_html($coupon->get_amount()).' грн · Діє до: '.esc_html($expiry?wp_date('d.m.Y H:i',$expiry->getTimestamp()):'—').'</p><p>Email: '.esc_html(implode(', ',$coupon->get_email_restrictions())).' · Ліміт: '.(int)$coupon->get_usage_limit().' · Використано: '.(int)$coupon->get_usage_count().'</p><p><a href="'.esc_url(get_edit_post_link($coupon->get_id(),'raw')).'">Відкрити купон WooCommerce</a></p></div>';
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="doit_ac_test_coupon_delete">';
            wp_nonce_field('doit_ac_test_coupon_delete'); submit_button('Видалити тестовий купон','secondary'); echo '</form>';
        } else {
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="doit_ac_test_coupon">';
            wp_nonce_field('doit_ac_test_coupon');
            echo '<p><label>Ваш тестовий email <input type="email" class="regular-text" name="test_email" required></label></p>';
            submit_button('Створити тестовий промокод','secondary'); echo '</form>';
        }
    }
    static function test_coupon_action() {
        if (!current_user_can('manage_woocommerce')) wp_die('Forbidden');
        check_admin_referer('doit_ac_test_coupon');
        $uid=get_current_user_id();
        $existing=(int)get_user_meta($uid,'doit_ac_test_coupon',true);
        if ($existing && wc_get_coupon_code_by_id($existing)) wp_die('Спочатку видаліть попередній тестовий купон.');
        $email=sanitize_email(wp_unslash($_POST['test_email'] ?? ''));
        if (!is_email($email)) wp_die('Введіть валідний тестовий email.');
        try {
            $coupon=self::create_coupon($email,true);
            update_user_meta($uid,'doit_ac_test_coupon',$coupon->get_id());
        } catch (Throwable $e) { wp_die(esc_html('Не вдалося створити тестовий купон: '.sanitize_text_field($e->getMessage())), 'DoIT Abandoned Carts', ['back_link'=>true]); }
        wp_safe_redirect(admin_url('admin.php?page=doit-ac-settings')); exit;
    }
    static function test_coupon_delete() {
        if (!current_user_can('manage_woocommerce')) wp_die('Forbidden');
        check_admin_referer('doit_ac_test_coupon_delete');
        $uid=get_current_user_id(); $id=(int)get_user_meta($uid,'doit_ac_test_coupon',true);
        if ($id) {
            $coupon=new WC_Coupon($id);
            if ($coupon->get_id() && $coupon->get_meta('_doit_ac_test')) $coupon->delete(true);
        }
        delete_user_meta($uid,'doit_ac_test_coupon');
        wp_safe_redirect(admin_url('admin.php?page=doit-ac-settings')); exit;
    }
    static function table() { global $wpdb; return $wpdb->prefix . 'doit_abandoned_carts'; }
    static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $t = self::table();
        dbDelta("CREATE TABLE $t (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            session_hash char(64) NOT NULL,
            email varchar(190) NOT NULL,
            consented tinyint unsigned NOT NULL DEFAULT 0,
            items longtext NOT NULL,
            total decimal(18,4) NOT NULL DEFAULT 0,
            currency varchar(8) NOT NULL,
            touched bigint unsigned NOT NULL,
            state varchar(20) NOT NULL DEFAULT 'active',
            token_hash char(64) DEFAULT NULL,
            expires bigint unsigned NOT NULL DEFAULT 0,
            sent_at bigint unsigned NOT NULL DEFAULT 0,
            recovered tinyint unsigned NOT NULL DEFAULT 0,
            coupon_id bigint unsigned NOT NULL DEFAULT 0,
            order_id bigint unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY session_hash (session_hash),
            KEY state_touched (state,touched),
            KEY email (email)
        ) " . $wpdb->get_charset_collate() . ";");
        update_option('doit_ac_schema',self::VERSION,false);
        if (!wp_next_scheduled('doit_ac_cleanup')) wp_schedule_event(time()+3600,'daily','doit_ac_cleanup');
    }
    static function boot() {
        if (!class_exists('WooCommerce')) return;
        if (get_option('doit_ac_schema')!==self::VERSION) self::install();
        add_action('woocommerce_after_checkout_billing_form',[self::class,'consent']);
        add_action('wp_enqueue_scripts',[self::class,'assets']);
        add_action('wp_ajax_doit_ac_track',[self::class,'track']);
        add_action('wp_ajax_nopriv_doit_ac_track',[self::class,'track']);
        add_action('woocommerce_checkout_order_created',[self::class,'ordered']);
        add_action('woocommerce_store_api_checkout_order_processed',[self::class,'ordered']);
        add_action('admin_menu',[self::class,'menu']);
        add_action('admin_post_doit_ac_send',[self::class,'send']);
        add_action('admin_post_doit_ac_test_coupon',[self::class,'test_coupon_action']);
        add_action('admin_post_doit_ac_test_coupon_delete',[self::class,'test_coupon_delete']);
        add_action('admin_post_doit_ac_delete',[self::class,'delete_cart']);
        add_action('template_redirect',[self::class,'recover']);
        add_action('doit_ac_cleanup',[self::class,'cleanup']);
    }
    static function session_hash() {
        return WC()->session ? hash_hmac('sha256',(string) WC()->session->get_customer_id(),wp_salt('auth')) : '';
    }
    static function consent() {
        if (!self::setting('consent')) return;
        echo '<p class="form-row form-row-wide"><label><input type="checkbox" id="doit_ac_consent" value="1"> Надіслати мені нагадування, якщо я не завершу замовлення</label></p>';
    }
    static function assets() {
        if (!is_checkout() || is_order_received_page()) return;
        wp_enqueue_script('doit-ac',plugins_url('assets/checkout.js',__FILE__),['jquery'],self::VERSION,true);
        wp_localize_script('doit-ac','doitAC',['url'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('doit_ac_track'),'requireConsent'=>(bool)self::setting('consent')]);
    }
    static function track() {
        check_ajax_referer('doit_ac_track','nonce');
        global $wpdb;
        if (!WC()->session || !WC()->cart) wp_send_json_error();
        $hash=self::session_hash(); $t=self::table();
        if (!$hash) wp_send_json_error();
        $email=sanitize_email(wp_unslash($_POST['email'] ?? ''));
        $old=$wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE session_hash=%s",$hash));
        $consented=self::setting('consent') && ($_POST['consent'] ?? '')==='1';
        if ((self::setting('consent') && !$consented) || !is_email($email) || self::suppressed($email) || WC()->cart->is_empty()) {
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
        $data=['session_hash'=>$hash,'email'=>$email,'consented'=>(int)$consented,'items'=>wp_json_encode($items),'total'=>WC()->cart->get_total('edit'),'currency'=>get_woocommerce_currency(),'touched'=>time(),'state'=>'active','order_id'=>0];
        if ($old) {
            if ($old->state==='active') $wpdb->update($t,$data,['id'=>$old->id,'state'=>'active']);
        } else $wpdb->insert($t,$data);
        wp_send_json_success();
    }
    static function ordered($order) {
        global $wpdb;
        if (!is_a($order,'WC_Order')) return;
        $t=self::table();
        // Attribute recovery only when the order actually uses the issued coupon.
        foreach ($order->get_coupon_codes() as $code) {
            $cid=wc_get_coupon_id_by_code($code);
            if ($cid) $wpdb->query($wpdb->prepare("UPDATE $t SET recovered=1, state='ordered', order_id=%d WHERE coupon_id=%d AND state IN ('sent','sending') AND email=%s",$order->get_id(),$cid,$order->get_billing_email()));
        }
        $hash=self::session_hash();
        if ($hash) $wpdb->query($wpdb->prepare("UPDATE $t SET state='ordered', order_id=%d WHERE session_hash=%s",$order->get_id(),$hash));
        if ($order->get_billing_email()) $wpdb->query($wpdb->prepare("UPDATE $t SET state='ordered',order_id=%d WHERE email=%s AND state IN ('active','sent','sending','failed')",$order->get_id(),$order->get_billing_email()));
    }
    static function existing_order($row) {
        return (bool) wc_get_orders(['billing_email'=>$row->email,'date_created'=>'>='.max(0,(int)$row->touched),'limit'=>1,'return'=>'ids','status'=>array_keys(wc_get_order_statuses())]);
    }
    static function menu() {
        add_submenu_page('woocommerce','Покинуті кошики','Покинуті кошики','manage_woocommerce','doit-ac',[self::class,'page']);
        add_submenu_page('woocommerce','Налаштування кошиків','Налаштування кошиків','manage_woocommerce','doit-ac-settings',[self::class,'settings_page']);
    }
    static function eligible($row) {
        return in_array($row->state,['active','failed'],true) && !(int)$row->sent_at && !(int)$row->coupon_id && $row->touched<=time()-self::setting('minutes')*60 && self::can_send($row) && $row->currency==='UAH' && get_woocommerce_currency()==='UAH' && !self::existing_order($row);
    }
    static function delete_cart() {
        if (!current_user_can('manage_woocommerce')) wp_die('Forbidden');
        $id=absint($_POST['id'] ?? 0); check_admin_referer('doit_ac_delete_'.$id);
        global $wpdb; $t=self::table();
        $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id=%d",$id));
        if ($row && $row->state!=='sending') {
            if ($wpdb->delete($t,['id'=>$id,'state'=>$row->state]) && $row->coupon_id && !$row->order_id) wp_trash_post($row->coupon_id);
        }
        wp_safe_redirect(admin_url('admin.php?page=doit-ac')); exit;
    }
    static function action_form($row,$action,$label) {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="margin:6px 0"><input type="hidden" name="action" value="doit_ac_'.esc_attr($action).'"><input type="hidden" name="id" value="'.(int)$row->id.'">';
        wp_nonce_field('doit_ac_'.$action.'_'.$row->id);
        submit_button($label,'secondary','submit',false); echo '</form>';
    }
    static function page() {
        if (!current_user_can('manage_woocommerce')) return;
        global $wpdb; $t=self::table(); $cutoff=time()-self::setting('minutes')*60;
        $stats=$wpdb->get_row($wpdb->prepare("SELECT SUM(state='active' AND touched>%d) AS live_count,SUM(state='active' AND touched<=%d) AS abandoned,SUM(sent_at>0 OR state='sent') AS mailed,SUM(recovered=1) AS recovered FROM $t",$cutoff,$cutoff));
        $page=max(1,absint($_GET['paged'] ?? 1)); $count=(int)$wpdb->get_var("SELECT COUNT(*) FROM $t");
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $t ORDER BY touched DESC LIMIT 50 OFFSET %d",($page-1)*50));
        echo '<div class="wrap"><h1>Покинуті кошики</h1><p>Лише ручна відправка. Статистика за збереженими записами; повернення — замовлення з персональним купоном, не обов’язково оплачене.</p><div style="display:flex;gap:16px;flex-wrap:wrap;margin:16px 0">';
        foreach (['live_count'=>'Активні','abandoned'=>'Покинуті','mailed'=>'Надіслано','recovered'=>'Повернені'] as $k=>$label)
            echo '<div style="background:white;border:1px solid #c3c4c7;padding:16px;min-width:140px"><strong>'.esc_html($label).'</strong><div style="font-size:24px;margin-top:8px">'.(int)($stats->$k ?? 0).'</div></div>';
        echo '</div><table class="widefat striped"><thead><tr><th>Email</th><th>Товари</th><th>Сума</th><th>Активність</th><th>Статус</th><th>Промокод</th><th>Надіслано</th><th>Дія</th></tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="8">Кошиків ще немає.</td></tr>';
        foreach ($rows as $row) {
            $names=[]; foreach ((array)json_decode($row->items,true) as $item) {
                $p=wc_get_product($item['variation_id'] ?: $item['product_id']);
                $names[]=($p?$p->get_name():'#'.$item['product_id']).' × '.$item['quantity'];
            }
            $status=$row->state==='active'?($row->touched<=$cutoff?'abandoned':'active'):$row->state;
            if ($row->recovered) $status='recovered';
            $labels=['active'=>['Активний','#2271b1'],'abandoned'=>['Покинутий','#996800'],'sent'=>['Лист надіслано','#50575e'],'sending'=>['Надсилання','#50575e'],'ordered'=>['Замовлення створено','#50575e'],'recovered'=>['Повернений','#00844a'],'failed'=>['Помилка','#b32d2e']];
            [$label,$color]=$labels[$status] ?? [$status,'#50575e'];
            $coupon=$row->coupon_id?new WC_Coupon($row->coupon_id):null;
            echo '<tr><td>'.esc_html($row->email).'</td><td>'.esc_html(implode(', ',$names)).'</td><td>'.wp_kses_post(wc_price($row->total,['currency'=>$row->currency])).'</td><td>'.esc_html(wp_date('d.m.Y H:i',$row->touched)).'</td><td><strong style="color:'.esc_attr($color).'">'.esc_html($label).'</strong></td><td>'.esc_html($coupon?$coupon->get_code():'—').'</td><td>'.esc_html($row->sent_at?wp_date('d.m.Y H:i',$row->sent_at):'—').'</td><td>';
            if (self::eligible($row)) {
                [$subject,$body]=self::message('DOIT-DEMO','','',true);
                echo '<details><summary>Попередній перегляд листа</summary><p><strong>'.esc_html($subject).'</strong></p><iframe title="Попередній перегляд листа" sandbox="" style="width:100%;min-width:280px;height:650px;border:1px solid #ddd" srcdoc="'.esc_attr($body).'"></iframe><p>Демонстраційний код; справжній буде створено при відправці.</p>';
                self::action_form($row,'send',$row->state==='failed'?'Повторити надсилання':'Надіслати пропозицію'); echo '</details>';
            } elseif ($status==='abandoned') echo '<p>Надсилання недоступне: перевірте згоду, відписку, валюту або наявність замовлення.</p>';
            if ($row->order_id) { $order=wc_get_order($row->order_id); if ($order) echo '<p><a href="'.esc_url($order->get_edit_order_url()).'">Замовлення #'.(int)$row->order_id.'</a></p>'; }
            if ($row->state!=='sending') { echo '<details><summary>Видалити кошик</summary><p>Видалити запис без можливості відновлення?</p>'; self::action_form($row,'delete','Підтвердити видалення'); echo '</details>'; }
            echo '</td></tr>';
        }
        echo '</tbody></table><p>'.wp_kses_post(paginate_links(['base'=>add_query_arg('paged','%#%',admin_url('admin.php?page=doit-ac')),'format'=>'','current'=>$page,'total'=>max(1,(int)ceil($count/50))])).'</p></div>';
    }
    static function send() {
        if (!current_user_can('manage_woocommerce')) wp_die('Forbidden',403);
        $id=absint($_POST['id'] ?? 0); check_admin_referer('doit_ac_send_'.$id);
        global $wpdb; $t=self::table();
        $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id=%d",$id));
        if (!$row || !self::eligible($row)) wp_die('Cart is not eligible.');
        if ($row->currency!=='UAH' || get_woocommerce_currency()!=='UAH') wp_die('MVP supports UAH only.');
        if (1!==$wpdb->update($t,['state'=>'sending'],['id'=>$id,'state'=>$row->state,'sent_at'=>0,'coupon_id'=>0])) wp_die('Already processed.');
        $coupon=null;
        $stage='token';
        $mail_error='';
        $capture_mail_error=static function($error) use (&$mail_error) { $mail_error=$error->get_error_message(); };
        try {
            $token=bin2hex(random_bytes(32)); $expiry=time()+self::setting('hours')*3600;
            $stage='coupon';
            $coupon=self::create_coupon($row->email);
            $expiry=$coupon->get_date_expires()->getTimestamp();
            $stage='database';
            $updated=$wpdb->update($t,['token_hash'=>hash('sha256',$token),'expires'=>$expiry,'coupon_id'=>$coupon->get_id()],['id'=>$id,'state'=>'sending']);
            if ($updated!==1) throw new RuntimeException('Coupon reference update failed: '.($wpdb->last_error ?: 'Cart state changed'));
            $stage='eligibility';
            if (!self::can_send($row) || self::existing_order($row)) throw new RuntimeException('Cart no longer eligible');
            $link=add_query_arg('doit_ac_recover',$token,home_url('/'));
            $unsubscribe=add_query_arg('doit_ac_unsubscribe',$token,home_url('/'));
            [$subject,$body]=self::message($coupon->get_code(),$link,$unsubscribe);
            $stage='mail';
            add_action('wp_mail_failed',$capture_mail_error);
            $headers=['Content-Type: text/html; charset=UTF-8'];
            $from=self::sender('from_email');
            $name=self::sender('from_name');
            if ($from!=='') {
                if (!is_email($from)) throw new RuntimeException('Invalid configured sender email');
                $headers[]='From: '.($name!==''?str_replace(['<','>','"'], '',$name).' <'.$from.'>':$from);
            }
            try { $accepted=wp_mail($row->email,$subject,$body,$headers); }
            finally { remove_action('wp_mail_failed',$capture_mail_error); }
            if (!$accepted) throw new RuntimeException($mail_error ?: 'wp_mail returned false');
            $stage='sent';
            $wpdb->update($t,['sent_at'=>time()],['id'=>$id]);
            $wpdb->update($t,['state'=>'sent'],['id'=>$id,'state'=>'sending']);
        } catch (Throwable $e) {
            if ($coupon && $coupon->get_id()) $coupon->delete(true);
            $wpdb->update($t,['state'=>'failed','token_hash'=>null,'coupon_id'=>0],['id'=>$id,'state'=>'sending']);
            $detail=sanitize_text_field($e->getMessage());
            // Diagnostics are restricted to the administrator initiating this request.
            wp_die(esc_html('Помилка на етапі '.$stage.': '.$detail), 'DoIT Abandoned Carts', ['back_link'=>true]);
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
            update_option(self::suppression_key($row->email),1,false);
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
        $rows=$wpdb->get_results($wpdb->prepare("SELECT id,coupon_id FROM $t WHERE touched<%d LIMIT 500",time()-self::setting('days')*DAY_IN_SECONDS));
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
