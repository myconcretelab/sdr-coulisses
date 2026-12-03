<?php
/**
 * Plugin Name: Coulisse — Gestion de troupe
 * Description: Spectacles, disponibilités, équipes, invitations et documentation pour les troupes.
 * Version: 1.17.7
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: sdr
 * Update URI: https://github.com/myconcretelab/sdr-coulisses
 */
defined('ABSPATH') || exit;
require_once __DIR__.'/includes/class-sdr-settings.php';
require_once __DIR__.'/includes/class-sdr-setup.php';
require_once __DIR__.'/includes/class-sdr-updates.php';
require_once __DIR__.'/includes/class-sdr-public-blocks.php';

final class SDR_Coulisses {
    const ROLES = ['joueur'=>'Joueur·se', 'mc'=>'MC', 'dj'=>'DJ'];
    const ITEM_CAPS = ['edit_sdr_item','read_sdr_item','delete_sdr_item','edit_sdr_items','edit_others_sdr_items','publish_sdr_items','read_private_sdr_items','delete_sdr_items','delete_private_sdr_items','delete_published_sdr_items','delete_others_sdr_items','edit_private_sdr_items','edit_published_sdr_items','upload_files'];
    const EVENT_CAPS = ['edit_sdr_events','edit_others_sdr_events','publish_sdr_events','read_private_sdr_events','delete_sdr_events','delete_private_sdr_events','delete_published_sdr_events','delete_others_sdr_events','edit_private_sdr_events','edit_published_sdr_events'];
    static function boot() {
        add_action('init', [__CLASS__, 'sync_roles'], 1);
        add_action('init', [__CLASS__, 'register']);
        add_action('transition_post_status', [__CLASS__, 'queue_new_event_email'], 10, 3);
        add_action('rest_after_insert_sdr_event', [__CLASS__, 'send_pending_event_email'], 10, 3);
        add_action('sdr_notify_new_event', [__CLASS__, 'notify_new_event']);
        add_action('rest_api_init', [__CLASS__, 'routes']);
        add_action('wp_insert_post',static function($id,$post,$update){
            if(!$update && $post->post_type==='sdr_event' && !metadata_exists('post',$id,'_sdr_team_title_style')) update_post_meta($id,'_sdr_team_title_style','with');
        },10,3);
        add_filter('wp_insert_post_empty_content',static fn($empty,$post)=>($post['post_type']??'')==='sdr_event'?false:$empty,10,2);
        add_filter('the_title',static function($title,$id){$post=$id?get_post($id):null;return $post && $post->post_type==='sdr_event' && trim($post->post_title)===''?self::event_name($post):$title;},10,2);
        add_action('enqueue_block_editor_assets', [__CLASS__, 'editor_block_data']);
        add_action('show_user_profile', [__CLASS__, 'user_fields']);
        add_action('edit_user_profile', [__CLASS__, 'user_fields']);
        add_action('personal_options_update', [__CLASS__, 'save_user_fields']);
        add_action('edit_user_profile_update', [__CLASS__, 'save_user_fields']);
        add_filter('get_avatar_data', [__CLASS__, 'avatar_data'], 20, 2);
        add_action('admin_menu',function(){if(current_theme_supports('sdr-coulisses-skin'))add_management_page('Import SDR','Import SDR','manage_options','sdr-import',[__CLASS__,'import_report']);});
        add_action('admin_menu',function(){
            $hook=add_submenu_page('edit.php?post_type=sdr_event','Le planning','Le planning','sdr_organize','sdr-equipes','__return_null');
            add_action('load-'.$hook,function(){wp_safe_redirect(SDR_Settings::workspace_url());exit;});
        });
        add_filter('post_row_actions',function($actions,$post){if($post->post_type==='sdr_event' && self::organizer())$actions['sdr_team']='<a href="'.esc_url(add_query_arg(['spectacle'=>$post->ID,'composer'=>'1'],SDR_Settings::workspace_url())).'">Composer l’équipe</a>';return $actions;},10,2);
        add_action('template_redirect', function() {
            if (SDR_Settings::is_workspace() || (is_page('connexion-facebook') && has_shortcode(get_post_field('post_content', get_queried_object_id()), 'sdr_facebook'))) { nocache_headers(); if (!is_user_logged_in()) { auth_redirect(); exit; } if(!self::member()) wp_die('Cet espace est réservé aux membres de la troupe.','Accès réservé',['response'=>403]); }
        });
        add_filter('login_redirect', function($to,$requested,$user) { return !is_wp_error($user) && $user instanceof WP_User && user_can($user,'sdr_member') && !user_can($user,'manage_options') ? SDR_Settings::workspace_url() : $to; },10,3);
        add_filter('login_message',function($message){return isset($_GET['sdr_admin'])?'<div class="message"><p>L’administration WordPress est réservée aux comptes « Administrateur ». Les membres et l’organisation utilisent les Coulisses.</p></div>'.$message:$message;});
        add_filter('show_admin_bar', function($show) { return self::member() && !current_user_can('manage_options') ? false : $show; });
        add_action('admin_init', function(){
            if(wp_doing_ajax() || !current_user_can('sdr_member') || current_user_can('manage_options')) return;
            global $pagenow;
            $id=absint($_GET['post']??$_POST['post_ID']??0);
            if($pagenow==='post.php' && $id && get_post_type($id)==='sdr_event' && self::organizer() && current_user_can('edit_post',$id)) return;
            wp_safe_redirect(SDR_Settings::workspace_url()); exit;
        });
        add_action('wp_enqueue_scripts', function(){
            wp_register_style('sdr-ui',plugins_url('assets/app.css',__FILE__),[], '1.17.7');
            wp_enqueue_style('sdr-public');
            if(SDR_Settings::is_workspace()){
                wp_enqueue_style('sdr-ui');wp_enqueue_style('sdr-documentation',plugins_url('assets/documentation.css',__FILE__),['sdr-ui'], '1.17.4');
                $accent=SDR_Settings::get('accent');if(sanitize_hex_color($accent))wp_add_inline_style('sdr-ui','body.sdr-workspace{--purple:'.$accent.';--sdr-accent:'.$accent.';}');
            }
        });
        add_shortcode('sdr_agenda', [__CLASS__, 'agenda']);
        add_shortcode('sdr_coulisses', [__CLASS__, 'app']);
        add_shortcode('sdr_facebook', [__CLASS__, 'facebook']);
    }
    static function activate() {
        add_role('sdr_member','Membre de la troupe',['read'=>true,'sdr_member'=>true]);
        add_role('sdr_organizer','Organisation',['read'=>true,'sdr_member'=>true,'sdr_organize'=>true]);
        self::sync_roles(true);
        global $wpdb;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$wpdb->prefix}sdr_responses (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            event_id bigint unsigned NOT NULL,
            user_id bigint unsigned NOT NULL,
            availability varchar(20) NOT NULL DEFAULT 'yes',
            roles text NOT NULL,
            selected_role varchar(20) NOT NULL DEFAULT '',
            updated_at datetime NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY event_user (event_id,user_id)
        ) {$wpdb->get_charset_collate()};");
        self::register(); flush_rewrite_rules();
    }
    static function sync_roles($force=false) {
        if(!$force && get_option('sdr_role_permissions_version')==='1.4.5') return;
        $organizer=get_role('sdr_organizer');
        if($organizer){
            foreach(['read','sdr_member','sdr_organize'] as $cap) $organizer->add_cap($cap);
            foreach(self::ITEM_CAPS as $cap) $organizer->remove_cap($cap);
            foreach(['edit_sdr_events','edit_others_sdr_events','publish_sdr_events','edit_published_sdr_events'] as $cap) $organizer->add_cap($cap);
        }
        $admin=get_role('administrator');
        if($admin){
            foreach(array_merge(['sdr_member','sdr_organize'],self::ITEM_CAPS,self::EVENT_CAPS) as $cap) $admin->add_cap($cap);
        }
        update_option('sdr_role_permissions_version','1.4.5',false);
    }
    static function register() {
        foreach(['sdr_event'=>['Spectacles','Spectacle','calendar-alt','spectacles'], 'sdr_venue'=>['Lieux','Lieu','location-alt','lieux'], 'sdr_team'=>['Troupes','Troupe','groups','troupes'], 'sdr_format'=>['Formats','Format','format-video','formats']] as $type=>$d) {
            register_post_type($type,['labels'=>['name'=>$d[0],'singular_name'=>$d[1],'add_new_item'=>'Ajouter : '.$d[1],'edit_item'=>'Modifier : '.$d[1]],'capability_type'=>$type==='sdr_event'?['sdr_event','sdr_events']:['sdr_item','sdr_items'],'map_meta_cap'=>true,'public'=>true,'show_in_rest'=>true,'menu_icon'=>'dashicons-'.$d[2],'supports'=>['title','editor','thumbnail','excerpt'],'rewrite'=>['slug'=>$d[3]],'has_archive'=>false]);
        }
        wp_register_style('sdr-roster',plugins_url('assets/roster.css',__FILE__),[], '1.11.0');
        register_block_type(__DIR__.'/blocks/agenda',['render_callback'=>[__CLASS__,'agenda']]);
        register_block_type(__DIR__.'/blocks/coulisses',['render_callback'=>[__CLASS__,'app']]);
        register_block_type(__DIR__.'/blocks/trombinoscope',['render_callback'=>[__CLASS__,'roster']]);
        wp_register_script('sdr-blocks',plugins_url('assets/blocks.js',__FILE__),['wp-blocks','wp-element','wp-block-editor','wp-components'],'1.4.1',true);
    }
    static function editor_block_data(){ wp_add_inline_script('sdr-blocks','window.SDRBlocks='.wp_json_encode(['members'=>self::roster_member_options()]).';','before'); }
    static function member(){ return is_user_logged_in() && current_user_can('sdr_member'); }
    static function organizer(){ return self::member() && current_user_can('sdr_organize'); }
    static function error($text,$status=400){ return new WP_Error('sdr_error',$text,['status'=>$status]); }
    static function meta($id,$key,$default=''){ $v=get_post_meta($id,'_sdr_'.$key,true); return $v==='' ? $default : $v; }
    static function fields($type) {
        if($type==='sdr_event') return ['date'=>['Date','date'],'time'=>['Début du spectacle','time'],'call_time'=>['Rendez-vous des membres','time'],'venue'=>['Lieu','sdr_venue'],'teams'=>['Troupes participantes','sdr_team_list'],'team_title_style'=>['Titre automatique : avec ou VS','team_title_style'],'format'=>['Format','sdr_format'],'capacity_joueur'=>['Places de joueurs de la troupe','number'],'capacity_mc'=>['Places MC','number'],'capacity_dj'=>['Places DJ','number'],'booking_url'=>['Lien de billetterie (facultatif)','url'],'closed'=>['Réponses fermées','boolean'],'intermission'=>['Avec entracte','boolean']];
        if($type==='sdr_venue') return ['address'=>['Adresse publique','text'],'city'=>['Commune','text'],'website'=>['Site internet','url'],'contact'=>['Contact interne (réservé à l’administration)','text'],'phone'=>['Téléphone du contact (privé)','tel'],'email'=>['E-mail du contact (privé)','email'],'contact_notes'=>['Autres informations de contact (privées)','textarea']];
        if($type==='sdr_team') return ['city'=>['Ville','text'],'website'=>['Site internet','url']];
        return [];
    }
    static function valid_date($v){ $d=DateTime::createFromFormat('!Y-m-d',$v); return $d && $d->format('Y-m-d')===$v; }
    static function profile($uid){
        $user=get_userdata($uid); $photo=(int)get_user_meta($uid,'sdr_profile_photo',true);
        $description=$user?trim((string)$user->description):'';
        if($description==='' && $user){
            $legacy=trim((string)get_user_meta($uid,'sdr_profile_description',true));
            if($legacy!==''){
                $migrated=wp_update_user(['ID'=>$uid,'description'=>$legacy]);
                if(!is_wp_error($migrated)) delete_user_meta($uid,'sdr_profile_description');
                $description=$legacy;
            }
        }
        return ['name'=>$user?$user->display_name:'','roles'=>metadata_exists('user',$uid,'sdr_roles')?(array)get_user_meta($uid,'sdr_roles',true):['joueur'],'stageOptIn'=>(bool)get_user_meta($uid,'sdr_stage_opt_in',true),'diet'=>get_user_meta($uid,'sdr_diet',true)?:'unspecified','gender'=>get_user_meta($uid,'sdr_gender',true),'experience'=>get_user_meta($uid,'sdr_experience',true),'description'=>$description,'likes'=>self::profile_list(get_user_meta($uid,'sdr_likes',true)),'dislikes'=>self::profile_list(get_user_meta($uid,'sdr_dislikes',true)),'photoId'=>$photo,'photoUrl'=>$photo?wp_get_attachment_image_url($photo,'medium'):'','rosterVisible'=>(bool)get_user_meta($uid,'sdr_roster_visible',true)];
    }
    static function profile_list($items){ return array_values(array_filter(array_map('sanitize_text_field',(array)$items),static fn($item)=>$item!=='')); }
    static function event_title($title){
        $parts=explode(' VS ',(string)$title,2);
        if(count($parts)!==2) return esc_html($title);
        return esc_html($parts[0]).' <span class="event-vs" aria-label="versus">VS</span> '.esc_html($parts[1]);
    }
    static function avatar_data($args,$id_or_email){
        $user=false;
        if($id_or_email instanceof WP_User) $user=$id_or_email;
        elseif($id_or_email instanceof WP_Comment){
            $user=$id_or_email->user_id?get_user_by('id',$id_or_email->user_id):false;
            if(!$user && $id_or_email->comment_author_email) $user=get_user_by('email',$id_or_email->comment_author_email);
        } elseif($id_or_email instanceof WP_Post){
            $user=$id_or_email->post_author?get_user_by('id',$id_or_email->post_author):false;
        } elseif(is_numeric($id_or_email)) $user=get_user_by('id',absint($id_or_email));
        elseif(is_string($id_or_email) && is_email($id_or_email)) $user=get_user_by('email',$id_or_email);
        if(!$user) return $args;
        $photo=(int)get_user_meta($user->ID,'sdr_profile_photo',true);
        if(!$photo || !wp_attachment_is_image($photo)) return $args;
        $size=max(32,min(512,(int)($args['size']??96)));
        $image=wp_get_attachment_image_src($photo,[$size,$size]);
        if(!$image) $image=wp_get_attachment_image_src($photo,'thumbnail');
        if(!$image) return $args;
        $args['url']=$image[0];
        $args['found_avatar']=true;
        return $args;
    }
    static function user_fields($user){
        if(!current_user_can('manage_options')) return; echo '<h2>Profil de troupe (privé)</h2><p><strong>Rôles artistiques</strong> — plusieurs choix possibles.</p>'; wp_nonce_field('sdr_user','sdr_user_nonce'); $p=self::profile($user->ID);
        foreach(self::ROLES as $k=>$label) echo '<label style="margin-right:20px"><input type="checkbox" name="sdr_roles[]" value="'.$k.'" '.checked(in_array($k,$p['roles']),true,false).'> '.esc_html($label).'</label>';
        echo '<p><label><input type="checkbox" name="sdr_stage_opt_in" value="1" '.checked($p['stageOptIn'],true,false).'> <strong>OK pour la scène</strong> — souhaite recevoir les invitations à jouer, faire le MC ou le DJ.</label></p>';
        echo '<p><label>Téléphone <input type="tel" name="sdr_phone" inputmode="tel" autocomplete="tel" maxlength="30" value="'.esc_attr(get_user_meta($user->ID,'sdr_phone',true)).'" placeholder="06 12 34 56 78"></label></p><p><label>Repas <select name="sdr_diet">';foreach(['unspecified'=>'À préciser','standard'=>'Sans préférence','vegetarian'=>'Végétarien','vegan'=>'Végétalien'] as $k=>$v)echo '<option value="'.esc_attr($k).'" '.selected($p['diet'],$k,false).'>'.esc_html($v).'</option>';echo '</select></label></p><p><label>Années d’impro <input type="number" min="0" max="80" name="sdr_experience" value="'.esc_attr($p['experience']).'"></label></p><p><label>Genre / désignation (facultatif) <input name="sdr_gender" maxlength="80" value="'.esc_attr($p['gender']).'"></label></p><p>Le téléphone et ces informations restent privés. Les membres peuvent compléter leurs préférences depuis leur espace personnel.</p>';
    }
    static function save_user_fields($uid){
        if(!current_user_can('manage_options') || !isset($_POST['sdr_user_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['sdr_user_nonce'])),'sdr_user')) return;
        delete_user_meta($uid,'sdr_profile_description');
        update_user_meta($uid,'sdr_roles',array_values(array_intersect(array_keys(self::ROLES),(array)($_POST['sdr_roles']??[]))));
        update_user_meta($uid,'sdr_stage_opt_in',isset($_POST['sdr_stage_opt_in']) && $_POST['sdr_stage_opt_in']==='1');
        $diet=sanitize_key($_POST['sdr_diet']??'unspecified');if(in_array($diet,['unspecified','standard','vegetarian','vegan'],true))update_user_meta($uid,'sdr_diet',$diet);
        update_user_meta($uid,'sdr_experience',($_POST['sdr_experience']??'')===''?'':min(80,absint($_POST['sdr_experience'])));
        update_user_meta($uid,'sdr_gender',sanitize_text_field(mb_substr(wp_unslash($_POST['sdr_gender']??''),0,80)));
        update_user_meta($uid,'sdr_phone',sanitize_text_field(mb_substr(wp_unslash($_POST['sdr_phone']??''),0,30)));
    }
    static function routes(){
        register_rest_route('sdr/v1','/dashboard',['methods'=>'GET','permission_callback'=>[__CLASS__,'member'],'callback'=>[__CLASS__,'dashboard']]);
        register_rest_route('sdr/v1','/archives',['methods'=>'GET','permission_callback'=>[__CLASS__,'member'],'callback'=>[__CLASS__,'archives']]);
        register_rest_route('sdr/v1','/event-options',['methods'=>'GET','permission_callback'=>[__CLASS__,'organizer'],'callback'=>[__CLASS__,'event_options']]);
        register_rest_route('sdr/v1','/venues',['methods'=>'POST','permission_callback'=>[__CLASS__,'organizer'],'callback'=>[__CLASS__,'create_venue']]);
        register_rest_route('sdr/v1','/teams',['methods'=>'POST','permission_callback'=>[__CLASS__,'organizer'],'callback'=>[__CLASS__,'create_team']]);
        register_rest_route('sdr/v1','/events',['methods'=>'POST','permission_callback'=>[__CLASS__,'organizer'],'callback'=>[__CLASS__,'create_event']]);
        register_rest_route('sdr/v1','/events/(?P<id>\d+)/edit',[
            ['methods'=>'GET','permission_callback'=>[__CLASS__,'organizer'],'callback'=>[__CLASS__,'edit_event_data']],
            ['methods'=>'POST','permission_callback'=>[__CLASS__,'organizer'],'callback'=>[__CLASS__,'update_event']],
        ]);
        register_rest_route('sdr/v1','/profile',['methods'=>'POST','permission_callback'=>[__CLASS__,'member'],'callback'=>[__CLASS__,'save_profile']]);
        register_rest_route('sdr/v1','/members',[
            ['methods'=>'GET','permission_callback'=>[__CLASS__,'organizer'],'callback'=>[__CLASS__,'list_members']],
            ['methods'=>'POST','permission_callback'=>[__CLASS__,'organizer'],'callback'=>[__CLASS__,'create_member']],
        ]);
        register_rest_route('sdr/v1','/members/(?P<id>\d+)',['methods'=>'POST','permission_callback'=>[__CLASS__,'organizer'],'callback'=>[__CLASS__,'update_member']]);
        register_rest_route('sdr/v1','/profile-photo',['methods'=>'POST','permission_callback'=>[__CLASS__,'member'],'callback'=>[__CLASS__,'save_profile_photo']]);
        register_rest_route('sdr/v1','/password',['methods'=>'POST','permission_callback'=>[__CLASS__,'member'],'callback'=>[__CLASS__,'save_password']]);
        register_rest_route('sdr/v1','/events/(?P<id>\d+)/response',['methods'=>'POST','permission_callback'=>[__CLASS__,'member'],'callback'=>[__CLASS__,'respond']]);
        register_rest_route('sdr/v1','/events/(?P<id>\d+)/selection',['methods'=>'POST','permission_callback'=>[__CLASS__,'organizer'],'callback'=>[__CLASS__,'select']]);
        register_rest_route('sdr/v1','/events/(?P<id>\d+)/manual-member',['methods'=>'POST','permission_callback'=>[__CLASS__,'organizer'],'callback'=>[__CLASS__,'add_manual_member']]);
        register_rest_route('sdr/v1','/events/(?P<id>\d+)/settings',['methods'=>'POST','permission_callback'=>[__CLASS__,'organizer'],'callback'=>[__CLASS__,'event_settings']]);
        register_rest_route('sdr/v1','/events/(?P<id>\d+)/finalize',['methods'=>'POST','permission_callback'=>[__CLASS__,'organizer'],'callback'=>[__CLASS__,'finalize_team']]);
    }
    static function event_options(){
        $result=['today'=>current_time('Y-m-d')];
        foreach(['venues'=>'sdr_venue','teams'=>'sdr_team','formats'=>'sdr_format'] as $key=>$type){
            $result[$key]=array_map(fn($post)=>['id'=>$post->ID,'name'=>$post->post_title,'address'=>$type==='sdr_venue'?self::meta($post->ID,'address'):'','city'=>in_array($type,['sdr_venue','sdr_team'],true)?self::meta($post->ID,'city'):''],get_posts(['post_type'=>$type,'post_status'=>'publish','numberposts'=>-1,'orderby'=>'title','order'=>'ASC']));
        }
        return $result;
    }
    static function venue_option($post){
        return ['id'=>(int)$post->ID,'name'=>$post->post_title,'address'=>self::meta($post->ID,'address'),'city'=>self::meta($post->ID,'city')];
    }
    static function create_venue($req){
        // A bounded creation action for organizers, without access to item administration.
        if(!self::organizer()) return self::error('Seule l’organisation peut ajouter un lieu.',403);
        $data=$req->get_json_params();
        if(!is_array($data)) return self::error('Le formulaire du lieu est incomplet.');
        $fields=[];
        foreach(['name'=>200,'city'=>120,'address'=>300,'website'=>2048,'contact'=>200,'phone'=>50,'email'=>254,'contact_notes'=>2000] as $key=>$limit){
            $value=$data[$key]??'';
            if(!is_string($value)) return self::error('Le champ « '.$key.' » est invalide.');
            $fields[$key]=trim($key==='contact_notes'?sanitize_textarea_field($value):sanitize_text_field($value));
            if(mb_strlen($fields[$key])>$limit) return self::error('Le champ « '.$key.' » est trop long.');
        }
        if($fields['name']==='') return self::error('Indique le nom du lieu.');
        if($fields['website']!=='' && (!filter_var($fields['website'],FILTER_VALIDATE_URL) || !in_array(strtolower(wp_parse_url($fields['website'],PHP_URL_SCHEME)??''),['http','https'],true))) return self::error('Indique un site web commençant par https:// ou http://.');
        if($fields['email']!=='' && !is_email($fields['email'])) return self::error('Indique une adresse e-mail valide pour le contact.');
        $normalize=static fn($value)=>mb_strtolower(preg_replace('/\s+/u',' ',trim($value)),'UTF-8');
        foreach(get_posts(['post_type'=>'sdr_venue','post_status'=>'publish','numberposts'=>-1]) as $post){
            if($normalize($post->post_title)===$normalize($fields['name']) && $normalize(self::meta($post->ID,'city'))===$normalize($fields['city'])){
                return ['created'=>false,'venue'=>self::venue_option($post)];
            }
        }
        $meta=[];
        foreach(['address','city','website','contact','phone','email','contact_notes'] as $key)$meta['_sdr_'.$key]=$fields[$key];
        $id=wp_insert_post(wp_slash(['post_type'=>'sdr_venue','post_status'=>'publish','post_author'=>get_current_user_id(),'post_title'=>$fields['name'],'meta_input'=>$meta]),true);
        if(is_wp_error($id) || !$id) return self::error('Impossible d’enregistrer le lieu. Réessaie.',500);
        return ['created'=>true,'venue'=>self::venue_option(get_post($id))];
    }
    static function create_team($req){
        if(!self::organizer()) return self::error('Seule l’organisation peut ajouter une troupe.',403);
        $data=$req->get_json_params();
        if(!is_array($data)) return self::error('Le formulaire de la troupe est incomplet.');
        $fields=[];
        foreach(['name'=>200,'city'=>120,'website'=>2048] as $key=>$limit){
            if(!is_string($data[$key]??'')) return self::error('Le champ « '.$key.' » est invalide.');
            $fields[$key]=trim(sanitize_text_field($data[$key]??''));
            if(mb_strlen($fields[$key])>$limit) return self::error('Le champ « '.$key.' » est trop long.');
        }
        if($fields['name']==='') return self::error('Indique le nom de la troupe.');
        if($fields['website']!=='' && (!filter_var($fields['website'],FILTER_VALIDATE_URL) || !in_array(strtolower(wp_parse_url($fields['website'],PHP_URL_SCHEME)??''),['http','https'],true))) return self::error('Indique un site web commençant par https:// ou http://.');
        $normalize=static fn($value)=>mb_strtolower(preg_replace('/\s+/u',' ',trim($value)),'UTF-8');
        foreach(get_posts(['post_type'=>'sdr_team','post_status'=>'publish','numberposts'=>-1]) as $post){
            if($normalize($post->post_title)===$normalize($fields['name']) && $normalize(self::meta($post->ID,'city'))===$normalize($fields['city'])) return ['created'=>false,'team'=>['id'=>$post->ID,'name'=>$post->post_title,'city'=>self::meta($post->ID,'city')]];
        }
        $id=wp_insert_post(wp_slash(['post_type'=>'sdr_team','post_status'=>'publish','post_author'=>get_current_user_id(),'post_title'=>$fields['name'],'meta_input'=>['_sdr_city'=>$fields['city'],'_sdr_website'=>esc_url_raw($fields['website'])]]),true);
        if(is_wp_error($id)||!$id) return self::error('Impossible d’enregistrer la troupe. Réessaie.',500);
        return ['created'=>true,'team'=>['id'=>$id,'name'=>$fields['name'],'city'=>$fields['city']]];
    }
    static function event_team_ids($id){
        if(metadata_exists('post',$id,'_sdr_teams')) return array_values(array_unique(array_filter(array_map('absint',(array)get_post_meta($id,'_sdr_teams',true)))));
        $legacy=(int)self::meta($id,'team',0);
        return $legacy?[$legacy]:[];
    }
    static function sync_event_teams($id,$teams){
        $teams=array_values(array_unique(array_map('absint',$teams)));
        update_post_meta($id,'_sdr_teams',$teams);
        update_post_meta($id,'_sdr_team',$teams[0]??0);
        // One scalar row per troupe keeps related-event queries exact and compatible with older events.
        delete_post_meta($id,'_sdr_event_team');
        foreach($teams as $team) add_post_meta($id,'_sdr_event_team',$team);
    }
    static function event_team_title_style($id){
        if(!metadata_exists('post',$id,'_sdr_team_title_style')) return 'versus';
        $style=get_post_meta($id,'_sdr_team_title_style',true);
        return in_array($style,['with','versus'],true)?$style:'versus';
    }
    static function automatic_event_title($teams,$format=0,$date='',$style='with'){
        $names=[];
        foreach($teams as $id){$post=get_post($id);if($post && $post->post_type==='sdr_team' && $post->post_status==='publish') $names[]=$post->post_title;}
        if($names){
            if($style==='versus') return implode(' VS ',array_merge([SDR_Settings::match_name()],$names));
            $last=array_pop($names);
            return SDR_Settings::match_name().' avec '.($names?implode(', ',$names).' et '.$last:$last);
        }
        $post=$format?get_post($format):null;
        $name=$post && $post->post_type==='sdr_format' && $post->post_status==='publish'?$post->post_title:'Spectacle';
        return $name.(self::valid_date($date)?' du '.wp_date('j F Y',(new DateTimeImmutable($date.' 12:00:00',wp_timezone()))->getTimestamp()):'');
    }
    static function event_name($post){
        return trim($post->post_title)!==''?$post->post_title:self::automatic_event_title(self::event_team_ids($post->ID),(int)self::meta($post->ID,'format'),self::meta($post->ID,'date'),self::event_team_title_style($post->ID));
    }
    static function event_form_fields($data,$event_id=0){
        if(!is_array($data)) return self::error('Le formulaire est incomplet.');
        foreach(['title','date','time','callTime','bookingUrl','description'] as $key){
            if(array_key_exists($key,$data) && !is_string($data[$key])) return self::error('Le champ « '.$key.' » est invalide.');
        }
        $title=trim(sanitize_text_field($data['title']??''));
        if(mb_strlen($title)>200) return self::error('Le titre ne peut pas dépasser 200 caractères.');
        $date=$data['date']??'';
        if(!self::valid_date($date)) return self::error('Indique une date de spectacle valide.');
        $meta=['_sdr_date'=>$date];
        foreach(['time'=>'time','callTime'=>'call_time'] as $field=>$key){
            $value=$data[$field]??'';
            if($value!=='' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/',$value)) return self::error('Les horaires doivent être compris entre 00:00 et 23:59.');
            $meta['_sdr_'.$key]=$value;
        }
        foreach(['venue'=>'sdr_venue','format'=>'sdr_format'] as $key=>$type){
            $id=$data[$key]??0;
            if(!is_int($id) || $id<0 || ($id && (get_post_type($id)!==$type || get_post_status($id)!=='publish'))) return self::error('La fiche choisie pour « '.$key.' » n’est plus disponible.');
            $meta['_sdr_'.$key]=$id;
        }
        $teams=$data['teams']??null;
        if(!array_key_exists('teams',$data)){
            $legacy=$data['team']??0;
            if(!is_int($legacy)||$legacy<0) return self::error('La troupe choisie est invalide.');
            $teams=$legacy?[$legacy]:[];
        }
        if(!is_array($teams)||!array_is_list($teams)||count($teams)>20) return self::error('Sélectionne jusqu’à 20 troupes.');
        foreach($teams as $team) if(!is_int($team)||$team<1||get_post_type($team)!=='sdr_team'||get_post_status($team)!=='publish') return self::error('Une troupe choisie n’est plus disponible. Actualise la liste.');
        $meta['_sdr_teams']=array_values(array_unique($teams));
        $meta['_sdr_team']=$meta['_sdr_teams'][0]??0;
        $style=array_key_exists('teamTitleStyle',$data)?$data['teamTitleStyle']:($event_id?self::event_team_title_style($event_id):'with');
        if(!is_string($style)||!in_array($style,['with','versus'],true)) return self::error('Choisis « Avec » ou « VS » pour le titre automatique.');
        $meta['_sdr_team_title_style']=$style;
        if(!is_array($data['capacity']??null)) return self::error('Précise le nombre de places pour chaque rôle.');
        foreach(self::ROLES as $key=>$label){
            $value=$data['capacity'][$key]??null;
            if(!is_int($value) || $value<0 || $value>30) return self::error('Les places doivent être comprises entre 0 et 30.');
            $meta['_sdr_capacity_'.$key]=$value;
        }
        $url=trim($data['bookingUrl']??'');
        if($url!=='' && (!filter_var($url,FILTER_VALIDATE_URL) || !in_array(strtolower(wp_parse_url($url,PHP_URL_SCHEME)??''),['http','https'],true))) return self::error('Indique un lien de billetterie commençant par https:// ou http://.');
        $meta['_sdr_booking_url']=esc_url_raw($url);
        if(!is_bool($data['closed']??false)) return self::error('L’état des inscriptions est invalide.');
        $meta['_sdr_closed']=!empty($data['closed']);
        if(!is_bool($data['intermission']??false)) return self::error('L’option d’entracte est invalide.');
        $meta['_sdr_intermission']=!empty($data['intermission']);
        return ['title'=>$title,'meta'=>$meta,'content'=>array_key_exists('description',$data)?wp_kses_post($data['description']):null];
    }
    static function create_event($req){
        if(!self::organizer() || !current_user_can('publish_sdr_events')) return self::error('Seule l’organisation peut créer un spectacle.',403);
        $data=$req->get_json_params();
        $fields=self::event_form_fields($data);
        if(is_wp_error($fields)) return $fields;
        if(isset($data['status']) && !is_string($data['status'])) return self::error('Choisis un statut valide.');
        $status=$data['status']??'publish';
        if(!in_array($status,['publish','draft'],true)) return self::error('Choisis un statut valide.');
        // Saving from the popup does not send a troupe announcement.
        remove_action('transition_post_status',[__CLASS__,'queue_new_event_email'],10);
        try {
            $id=wp_insert_post(wp_slash(['post_type'=>'sdr_event','post_status'=>$status,'post_author'=>get_current_user_id(),'post_title'=>$fields['title'],'post_content'=>$fields['content']??'','meta_input'=>$fields['meta']]),true);
        } finally {
            add_action('transition_post_status',[__CLASS__,'queue_new_event_email'],10,3);
        }
        if(is_wp_error($id)||!$id) return self::error('Impossible d’enregistrer le spectacle. Réessaie.',500);
        self::sync_event_teams($id,$fields['meta']['_sdr_teams']);
        return ['id'=>$id,'status'=>$status,'event'=>self::event_data(get_post($id)),'editUrl'=>get_edit_post_link($id,'raw')];
    }
    static function event_edit_revision($post){
        $values=[$post->post_title,$post->post_content,$post->post_modified_gmt];
        foreach(['date','time','call_time','venue','team','teams','format','booking_url','closed','intermission','capacity_joueur','capacity_mc','capacity_dj'] as $key) $values[]=self::meta($post->ID,$key);
        $values[]=self::event_team_title_style($post->ID);
        return hash('sha256',wp_json_encode($values));
    }
    static function edit_event_data($req){
        $id=(int)$req['id'];
        if(!self::editable_event($id) || !current_user_can('edit_post',$id)) return self::error('Spectacle introuvable.',404);
        $post=get_post($id);
        $hasBlocks=has_blocks($post);
        $result=['id'=>$id,'title'=>$post->post_title,'date'=>self::meta($id,'date'),'time'=>self::meta($id,'time'),'callTime'=>self::meta($id,'call_time'),'venue'=>(int)self::meta($id,'venue'),'team'=>(int)self::meta($id,'team'),'format'=>(int)self::meta($id,'format'),'capacity'=>[],'closed'=>(bool)self::meta($id,'closed',false),'intermission'=>(bool)self::meta($id,'intermission',false),'bookingUrl'=>self::meta($id,'booking_url'),'hasBlocks'=>$hasBlocks,'revision'=>self::event_edit_revision($post),'editUrl'=>get_edit_post_link($id,'raw')];
        $result['teams']=self::event_team_ids($id);
        $result['teamTitleStyle']=self::event_team_title_style($id);
        if(!$hasBlocks) $result['description']=$post->post_content;
        foreach(self::ROLES as $key=>$label) $result['capacity'][$key]=(int)self::meta($id,'capacity_'.$key,0);
        $response=rest_ensure_response($result);
        $response->header('Cache-Control','no-store, private');
        return $response;
    }
    static function update_event($req){
        $id=(int)$req['id'];
        if(!self::editable_event($id) || !current_user_can('edit_post',$id)) return self::error('Spectacle introuvable.',404);
        return self::locked($id,function()use($req,$id){
            global $wpdb;
            $data=$req->get_json_params();
            $fields=self::event_form_fields($data,$id);
            if(is_wp_error($fields)) return $fields;
            $post=get_post($id);
            if(!is_string($data['revision']??null) || $data['revision']!==self::event_edit_revision($post)) return self::error('Ce spectacle a changé depuis l’ouverture de la fenêtre. Ferme-la puis rouvre-la avant de réessayer.',409);
            if(has_blocks($post) && array_key_exists('description',$data)) return self::error('La présentation en blocs se modifie dans Gutenberg.',400);
            foreach(self::ROLES as $key=>$label){
                $assigned=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}sdr_responses WHERE event_id=%d AND selected_role=%s",$id,$key));
                if($fields['meta']['_sdr_capacity_'.$key]<$assigned) return self::error('Retire des sélections avant de réduire les places de '.$label.'.');
            }
            $changes=['ID'=>$id,'post_title'=>$fields['title']];
            if($fields['content']!==null) $changes['post_content']=$fields['content'];
            $saved=wp_update_post(wp_slash($changes),true);
            if(is_wp_error($saved) || !$saved) return self::error('Impossible de modifier le spectacle. Réessaie.',500);
            foreach($fields['meta'] as $key=>$value) update_post_meta($id,$key,$value);
            self::sync_event_teams($id,$fields['meta']['_sdr_teams']);
            delete_post_meta($id,'_sdr_team_finalized_hash');
            return ['saved'=>true,'event'=>self::event_data(get_post($id))];
        });
    }
    static function member_account($user){
        $type=in_array('administrator',$user->roles,true)?'administrator':(in_array('sdr_organizer',$user->roles,true)?'organizer':'member');
        return ['id'=>(int)$user->ID,'name'=>$user->display_name,'email'=>$user->user_email,'phone'=>(string)get_user_meta($user->ID,'sdr_phone',true),'roles'=>self::profile($user->ID)['roles'],'stageOptIn'=>(bool)get_user_meta($user->ID,'sdr_stage_opt_in',true),'accountType'=>$type,'editable'=>(bool)self::editable_member($user->ID)];
    }
    static function editable_member($id){
        $user=get_userdata($id);
        return $user && $user->roles && !array_diff($user->roles,['sdr_member','sdr_organizer']) && !get_user_meta($id,'sdr_demo',true) ? $user : false;
    }
    static function list_members(){
        $members=array_values(array_filter(get_users(['role__in'=>['sdr_member','sdr_organizer','administrator'],'orderby'=>'display_name','order'=>'ASC']),static function($user){
            if(get_user_meta($user->ID,'sdr_demo',true)) return false;
            if(array_intersect($user->roles,['sdr_member','sdr_organizer'])) return true;
            return in_array('administrator',$user->roles,true) && (metadata_exists('user',$user->ID,'sdr_roles') || get_user_meta($user->ID,'sdr_stage_opt_in',true));
        }));
        $response=rest_ensure_response(array_map([__CLASS__,'member_account'],$members));
        $response->header('Cache-Control','no-store, private');
        return $response;
    }
    static function member_input($req){
        $data=$req->get_json_params();
        if(!is_array($data) || !is_string($data['name']??null) || !is_string($data['email']??null) || !is_string($data['phone']??null) || !is_array($data['roles']??null) || !is_bool($data['stageOptIn']??null) || !is_bool($data['invite']??null)) return self::error('Vérifie les informations du membre.');
        $name=trim(sanitize_text_field($data['name']));
        $email=trim($data['email']);
        $phone=trim(sanitize_text_field($data['phone']));
        if($name==='' || mb_strlen($name)>100) return self::error('Indique un nom de 100 caractères maximum.');
        if(!is_email($email) || strlen($email)>100) return self::error('Indique une adresse email valide.');
        if(mb_strlen($phone)>30) return self::error('Le téléphone ne peut pas dépasser 30 caractères.');
        if(count($data['roles'])>count(self::ROLES) || count(array_filter($data['roles'],'is_string'))!==count($data['roles']) || array_diff($data['roles'],array_keys(self::ROLES))) return self::error('Choisis des rôles artistiques valides.');
        return ['name'=>$name,'email'=>sanitize_email($email),'phone'=>$phone,'roles'=>array_values(array_unique($data['roles'])),'stageOptIn'=>$data['stageOptIn'],'invite'=>$data['invite']];
    }
    static function save_member_meta($id,$input){
        update_user_meta($id,'sdr_roles',$input['roles']);
        update_user_meta($id,'sdr_stage_opt_in',$input['stageOptIn']);
        update_user_meta($id,'sdr_phone',$input['phone']);
    }
    static function create_member($req){
        $input=self::member_input($req); if(is_wp_error($input)) return $input;
        if(email_exists($input['email'])) return self::error('Cette adresse email est déjà utilisée par un compte.');
        $login='sdr-membre-'.strtolower(wp_generate_password(12,false,false));
        while(username_exists($login)) $login='sdr-membre-'.strtolower(wp_generate_password(12,false,false));
        $id=wp_insert_user(['user_login'=>$login,'user_pass'=>wp_generate_password(32,true,true),'user_email'=>$input['email'],'display_name'=>$input['name'],'role'=>'sdr_member']);
        if(is_wp_error($id)) return self::error($id->get_error_message());
        self::save_member_meta($id,$input);
        if($input['invite']) wp_new_user_notification($id,null,'user');
        return rest_ensure_response(self::member_account(get_userdata($id)));
    }
    static function update_member($req){
        $id=(int)$req['id']; $user=self::editable_member($id);
        if(!$user) return self::error('Compte introuvable ou non modifiable dans les Coulisses.',404);
        $input=self::member_input($req); if(is_wp_error($input)) return $input;
        $other=email_exists($input['email']);
        if($other && (int)$other!==$id) return self::error('Cette adresse email est déjà utilisée par un compte.');
        $updated=wp_update_user(['ID'=>$id,'display_name'=>$input['name'],'user_email'=>$input['email']]);
        if(is_wp_error($updated)) return self::error($updated->get_error_message());
        self::save_member_meta($id,$input);
        if($input['invite']) wp_new_user_notification($id,null,'user');
        return rest_ensure_response(self::member_account(get_userdata($id)));
    }
    static function save_profile($req){
        $uid=get_current_user_id(); $data=$req->get_json_params();
        if(!is_array($data['roles']??null) || array_diff($data['roles'],array_keys(self::ROLES))) return self::error('Choisis des rôles valides.');
        if(!in_array($data['diet']??'', ['unspecified','standard','vegetarian','vegan'],true)) return self::error('Repas invalide.');
        $experience=$data['experience']??''; if($experience!=='' && (filter_var($experience,FILTER_VALIDATE_INT)===false || $experience<0 || $experience>80)) return self::error('Indique entre 0 et 80 années d’impro.');
        if(!is_string($data['description']??'') || mb_strlen($data['description']??'')>600) return self::error('La description ne peut pas dépasser 600 caractères.');
        foreach(['likes','dislikes'] as $key){ if(!is_array($data[$key]??null) || count($data[$key])>12) return self::error('Ajoute jusqu’à 12 éléments par liste.'); foreach($data[$key] as $item) if(!is_string($item) || mb_strlen($item)>60) return self::error('Chaque élément doit faire 60 caractères maximum.'); }
        if(array_key_exists('stageOptIn',$data) && !is_bool($data['stageOptIn'])) return self::error('Le choix « OK pour la scène » est invalide.');
        $updated=wp_update_user(['ID'=>$uid,'description'=>sanitize_textarea_field($data['description'])]);
        if(is_wp_error($updated)) return self::error('La biographie du compte n’a pas pu être enregistrée. Réessaie.',500);
        delete_user_meta($uid,'sdr_profile_description');
        foreach(['roles'=>array_values(array_unique($data['roles'])),'diet'=>$data['diet'],'gender'=>sanitize_text_field(mb_substr($data['gender']??'',0,80)),'experience'=>$experience,'likes'=>self::profile_list($data['likes']),'dislikes'=>self::profile_list($data['dislikes']),'roster_visible'=>!empty($data['rosterVisible'])] as $k=>$v) update_user_meta($uid,'sdr_'.$k,$v);
        if(array_key_exists('stageOptIn',$data)) update_user_meta($uid,'sdr_stage_opt_in',$data['stageOptIn']);
        return self::profile($uid);
    }
    static function save_profile_photo($req){
        $files=$req->get_file_params(); $file=$files['photo']??null;
        if(!$file || !empty($file['error'])) return self::error('Choisis une photo avant de continuer.');
        if(($file['size']??0)>5*1024*1024) return self::error('La photo doit peser moins de 5 Mo.');
        require_once ABSPATH.'wp-admin/includes/file.php';
        require_once ABSPATH.'wp-admin/includes/image.php';
        $checked=wp_check_filetype_and_ext($file['tmp_name'],$file['name']);
        if(!in_array($checked['type']??'', ['image/jpeg','image/png','image/webp'],true)) return self::error('Utilise une image JPG, PNG ou WebP.');
        $upload=wp_handle_upload($file,['test_form'=>false,'mimes'=>['jpg|jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp']]);
        if(isset($upload['error'])) return self::error('La photo n’a pas pu être envoyée. Réessaie.');
        $attachment=wp_insert_attachment(['post_mime_type'=>$upload['type'],'post_title'=>sanitize_file_name(pathinfo($upload['file'],PATHINFO_FILENAME)),'post_status'=>'inherit'],$upload['file']);
        if(is_wp_error($attachment)){ @unlink($upload['file']); return self::error('La photo n’a pas pu être enregistrée. Réessaie.',500); }
        wp_update_attachment_metadata($attachment,wp_generate_attachment_metadata($attachment,$upload['file']));
        $old=(int)get_user_meta(get_current_user_id(),'sdr_profile_photo',true);
        update_user_meta(get_current_user_id(),'sdr_profile_photo',$attachment);
        if($old && $old!==$attachment) wp_delete_attachment($old,true);
        return self::profile(get_current_user_id());
    }
    static function save_password($req){
        $uid=get_current_user_id(); $user=get_userdata($uid); $data=$req->get_json_params();
        $current=$data['currentPassword']??''; $new=$data['newPassword']??'';
        if(!is_string($current)||!is_string($new)) return self::error('Informations de mot de passe invalides.');
        $attempts=(int)get_transient('sdr_password_attempts_'.$uid);
        if($attempts>=5) return self::error('Trop d’essais. Attends quinze minutes avant de recommencer.',429);
        if(!wp_check_password($current,$user->user_pass,$uid)){
            set_transient('sdr_password_attempts_'.$uid,$attempts+1,15*MINUTE_IN_SECONDS);
            return self::error('Le mot de passe actuel est incorrect.',403);
        }
        if(strlen($new)>4096) return self::error('Le nouveau mot de passe est trop long.');
        if(mb_strlen($new)<12) return self::error('Choisis au moins 12 caractères.');
        if(wp_check_password($new,$user->user_pass,$uid)) return self::error('Choisis un mot de passe différent de l’actuel.');
        $lower=mb_strtolower($new);
        foreach(array_filter([$user->user_login,$user->user_email,$user->display_name]) as $personal){
            if(mb_strlen($personal)>=4 && str_contains($lower,mb_strtolower($personal))) return self::error('Évite d’utiliser ton identifiant, ton nom ou ton adresse email dans le mot de passe.');
        }
        delete_transient('sdr_password_attempts_'.$uid);
        wp_set_password($new,$uid);
        // wp_set_password invalidates every session. Create one fresh session for this browser only.
        $expiration=time()+14*DAY_IN_SECONDS;
        $token=WP_Session_Tokens::get_instance($uid)->create($expiration);
        wp_set_auth_cookie($uid,true,is_ssl(),$token);
        $_COOKIE[LOGGED_IN_COOKIE]=wp_generate_auth_cookie($uid,$expiration,'logged_in',$token);
        wp_set_current_user($uid);
        return ['saved'=>true,'nonce'=>wp_create_nonce('wp_rest')];
    }
    static function events($upcoming=true){
        return get_posts(['post_type'=>'sdr_event','post_status'=>'publish','numberposts'=>-1,'meta_key'=>'_sdr_date','orderby'=>'meta_value','order'=>'ASC','meta_query'=>$upcoming ? [['key'=>'_sdr_date','value'=>current_time('Y-m-d'),'compare'=>'>=','type'=>'DATE']] : []]);
    }
    static function event_data($p){
        $id=$p->ID; $venue=(int)self::meta($id,'venue'); $format=(int)self::meta($id,'format'); $teams=[];
        foreach(self::event_team_ids($id) as $team){$post=get_post($team);if($post && $post->post_type==='sdr_team' && $post->post_status==='publish') $teams[]=['id'=>$team,'name'=>$post->post_title,'url'=>get_permalink($team)];}
        $d=['id'=>$id,'title'=>self::event_name($p),'date'=>self::meta($id,'date'),'time'=>self::meta($id,'time'),'callTime'=>self::meta($id,'call_time'),'venue'=>$venue?get_post_field('post_title',$venue):'Lieu à préciser','city'=>$venue?self::meta($venue,'city'):'','address'=>$venue?self::meta($venue,'address'):'','venueUrl'=>$venue?get_permalink($venue):'','format'=>$format?get_post_field('post_title',$format):'Format à inventer','formatUrl'=>$format?get_permalink($format):'','teams'=>$teams,'team'=>implode(' · ',array_column($teams,'name')),'teamUrl'=>count($teams)===1?$teams[0]['url']:'','closed'=>(bool)self::meta($id,'closed',false),'intermission'=>(bool)self::meta($id,'intermission',false),'intermissionSet'=>metadata_exists('post',$id,'_sdr_intermission'),'url'=>get_permalink($id),'capacity'=>[]];
        foreach(self::ROLES as $k=>$v) $d['capacity'][$k]=(int)self::meta($id,'capacity_'.$k,0);
        return $d;
    }
    static function email_available($user){
        $email=strtolower(trim($user->user_email??''));
        return $email!=='' && is_email($email) && !str_ends_with($email,'.invalid') && !str_ends_with($email,'.test');
    }
    static function email_name($user){ return trim($user->first_name) ?: $user->display_name; }
    static function member_email_recipients(){
        $recipients=[];
        foreach(get_users(['orderby'=>'display_name','order'=>'ASC']) as $user){
            $memberRole=(bool)array_intersect($user->roles,['sdr_member','sdr_organizer']);
            $adminMember=in_array('administrator',$user->roles,true) && (bool)get_user_meta($user->ID,'sdr_roles',true);
            if((!$memberRole && !$adminMember) || get_user_meta($user->ID,'sdr_demo',true) || !self::email_available($user)) continue;
            $recipients[$user->ID]=$user;
        }
        return $recipients;
    }
    static function event_email_details($event){
        $date=self::meta($event->ID,'date');
        $stamp=$date && self::valid_date($date) ? (new DateTimeImmutable($date.' 12:00:00',wp_timezone()))->getTimestamp() : 0;
        $data=self::event_data($event);
        return [
            'date'=>$stamp?wp_date('l j F Y',$stamp):'Date à préciser',
            'title'=>$data['title'],
            'venue'=>$data['venue'],
            'time'=>$data['time']?str_replace(':','h',$data['time']):'à préciser',
            'callTime'=>$data['callTime']?str_replace(':','h',$data['callTime']):'à préciser',
            'team'=>$data['team'],
            'url'=>SDR_Settings::workspace_url(),
        ];
    }
    static function send_plain_email($user,$subject,$lines){
        $body='Bonjour '.self::email_name($user).",\n\n".implode("\n",$lines)."\n\nÀ bientôt,\n".SDR_Settings::name();
        return wp_mail($user->user_email,$subject,$body,SDR_Settings::mail_headers(['Content-Type: text/plain; charset=UTF-8']));
    }
    static function queue_new_event_email($newStatus,$oldStatus,$post){
        if($post->post_type!=='sdr_event' || $newStatus!=='publish' || $oldStatus==='publish') return;
        update_post_meta($post->ID,'_sdr_date_announcement_pending',1);
        if(!wp_next_scheduled('sdr_notify_new_event',[$post->ID])) wp_schedule_single_event(time()+60,'sdr_notify_new_event',[$post->ID]);
    }
    static function send_pending_event_email($post,$request,$creating){
        if($post->post_status==='publish' && get_post_meta($post->ID,'_sdr_date_announcement_pending',true)) self::notify_new_event($post->ID);
    }
    static function notify_new_event($eventId){
        return SDR_Event_Reminders::automatic_announcement($eventId);
    }
    static function season($today){
        // August keeps the completed season visible until September's rollover.
        $year=(int)substr($today,0,4)-((int)substr($today,5,2)<9?1:0);
        return ['start'=>$year.'-09-01','end'=>($year+1).'-07-31','label'=>$year.' — '.($year+1)];
    }
    static function season_stats($season,$today){
        if(!self::organizer()) return null;
        global $wpdb;
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT r.event_id,r.user_id,r.availability,r.roles,r.selected_role,d.meta_value AS event_date
             FROM {$wpdb->prefix}sdr_responses r
             INNER JOIN {$wpdb->posts} p ON p.ID=r.event_id AND p.post_type='sdr_event' AND p.post_status='publish'
             INNER JOIN {$wpdb->postmeta} d ON d.post_id=p.ID AND d.meta_key='_sdr_date'
             WHERE d.meta_value BETWEEN %s AND %s",
            $season['start'],$season['end']
        ),ARRAY_A);
        $players=[];
        $users=get_users(['role__in'=>['sdr_member','sdr_organizer','administrator'],'orderby'=>'display_name']);
        foreach($users as $user){
            if(get_user_meta($user->ID,'sdr_demo',true)) continue;
            $roles=get_user_meta($user->ID,'sdr_roles',true);
            // Administrative accounts without a troupe profile are not players.
            if(!$roles && in_array('administrator',$user->roles,true)) continue;
            if(!in_array('joueur',is_array($roles)?$roles:['joueur'],true)) continue;
            $players[$user->ID]=['id'=>(int)$user->ID,'name'=>$user->display_name,'proposed'=>0,'played'=>0];
        }
        foreach($rows as $row){
            $roles=json_decode($row['roles'],true);
            $proposed=in_array($row['availability'],['yes','maybe'],true) && is_array($roles) && in_array('joueur',$roles,true);
            $played=$row['selected_role']==='joueur' && $row['event_date']<$today;
            if(!$proposed && !$played) continue;
            $uid=(int)$row['user_id'];
            if(!isset($players[$uid])){
                $user=get_userdata($uid);
                if(!$user || get_user_meta($uid,'sdr_demo',true)) continue;
                $players[$uid]=['id'=>$uid,'name'=>$user->display_name,'proposed'=>0,'played'=>0];
            }
            if($proposed) $players[$uid]['proposed']++;
            if($played) $players[$uid]['played']++;
        }
        return ['players'=>array_values($players)];
    }
    /** Opted-in troupe members, including administrators with an artistic role. */
    static function planning_members(){
        return array_values(array_filter(get_users(['role__in'=>['sdr_member','sdr_organizer','administrator'],'orderby'=>'display_name']),static function($user){
            return !get_user_meta($user->ID,'sdr_demo',true) && get_user_meta($user->ID,'sdr_stage_opt_in',true) && (array_intersect($user->roles,['sdr_member','sdr_organizer']) || get_user_meta($user->ID,'sdr_roles',true));
        }));
    }
    static function response_progress($responses,$member_ids){
        $responded=array_unique(array_map('intval',array_column($responses,'userId')));
        $pending=count(array_diff(array_unique(array_map('intval',$member_ids)),$responded));
        return ['total'=>count($responded)+$pending,'pending'=>$pending];
    }
    static function dashboard(){
        global $wpdb; $uid=get_current_user_id(); $events=[]; $members=self::organizer()?self::planning_members():[]; $member_ids=array_column($members,'ID');
        foreach(self::events() as $p){ $e=self::event_data($p); $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}sdr_responses WHERE event_id=%d",$p->ID),ARRAY_A); $e['responses']=[]; $e['mine']=null;
            foreach($rows as $r){ $u=get_userdata($r['user_id']); if(!$u) continue; $item=['userId'=>(int)$r['user_id'],'name'=>$u->display_name,'availability'=>$r['availability'],'roles'=>json_decode($r['roles'],true)?:[],'selectedRole'=>$r['selected_role'],'addedByOrganization'=>(bool)get_post_meta($p->ID,'_sdr_manual_member_'.$r['user_id'],true)]; if((int)$r['user_id']===$uid) $e['mine']=$item; if(self::organizer()) $item['diet']=get_user_meta($r['user_id'],'sdr_diet',true)?:'unspecified'; $e['responses'][]=$item; }
            if(self::organizer()){
                $e['responseProgress']=self::response_progress($e['responses'],$member_ids);
                $e['teamNotified']=self::team_notified($p->ID,$rows);
            }
            $events[]=$e;
        }
        $result=['user'=>array_merge(['id'=>$uid],self::profile($uid)),'organizer'=>self::organizer(),'administrator'=>current_user_can('manage_options'),'events'=>$events,'facebookReady'=>class_exists('NextendSocialLogin') && isset(NextendSocialLogin::$enabledProviders['facebook'])];
        if(self::organizer()) $result['members']=array_map(fn($u)=>['id'=>(int)$u->ID,'name'=>$u->display_name,'roles'=>self::profile($u->ID)['roles']],$members);
        $today=current_time('Y-m-d');
        $result['season']=self::season($today);
        if(self::organizer()) $result['seasonStats']=self::season_stats($result['season'],$today);
        $res=rest_ensure_response($result); $res->header('Cache-Control','no-store, private'); return $res;
    }
    static function archives(){
        global $wpdb;
        $today=current_time('Y-m-d');$uid=get_current_user_id();$events=[];$seasons=[];
        $posts=get_posts(['post_type'=>'sdr_event','post_status'=>'publish','numberposts'=>-1,'meta_key'=>'_sdr_date','orderby'=>['meta_value'=>'DESC','ID'=>'DESC'],'meta_query'=>[['key'=>'_sdr_date','value'=>$today,'compare'=>'<','type'=>'DATE']]]);
        $responses=[];
        if($posts){
            $ids=implode(',',array_map(fn($post)=>(int)$post->ID,$posts));
            foreach($wpdb->get_results("SELECT event_id,user_id,availability,roles,selected_role FROM {$wpdb->prefix}sdr_responses WHERE event_id IN ($ids)",ARRAY_A) as $row) $responses[$row['event_id']][]=$row;
        }
        foreach($posts as $post){
            $event=self::event_data($post);
            if(!self::valid_date($event['date'])) continue;
            $season=self::season($event['date']);
            // Keep August dates accessible without including them in a September–July season.
            $summer=substr($event['date'],5,2)==='08';
            $key=$summer?'summer-'.substr($event['date'],0,4):$season['start'];
            $seasons[$key]=['id'=>$key,'label'=>$summer?'Août '.substr($event['date'],0,4).' · hors saison':$season['label']];
            $event['season']=$key;$event['responses']=[];$event['mine']=null;
            foreach($responses[$post->ID]??[] as $row){
                $user=get_userdata($row['user_id']);if(!$user) continue;
                $item=['userId'=>(int)$user->ID,'name'=>$user->display_name,'availability'=>$row['availability'],'roles'=>json_decode($row['roles'],true)?:[],'selectedRole'=>$row['selected_role'],'addedByOrganization'=>(bool)get_post_meta($post->ID,'_sdr_manual_member_'.$row['user_id'],true)];
                if((int)$user->ID===$uid) $event['mine']=$item;
                if(self::organizer() || $item['selectedRole'] || (int)$user->ID===$uid) $event['responses'][]=$item;
            }
            $events[]=$event;
        }
        $res=rest_ensure_response(['events'=>$events,'seasons'=>array_values($seasons)]);
        $res->header('Cache-Control','no-store, private');return $res;
    }
    static function editable_event($id){ return get_post_type($id)==='sdr_event' && get_post_status($id)==='publish' && self::meta($id,'date')>=current_time('Y-m-d'); }
    static function locked($id,$fn){ global $wpdb; $key='sdr_event_'.$id; if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$key))!==1) return self::error('Une mise à jour est en cours. Réessaie.',409); try{return $fn();} finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$key));} }
    static function respond($req){
        return self::save_response((int)$req['id'],get_current_user_id(),$req->get_json_params());
    }
    /** Shared by the authenticated form and the limited, personal email link. */
    static function save_response($id,$uid,$data,$only_missing=false){
        return self::locked($id,fn()=>self::write_response($id,$uid,$data,$only_missing));
    }
    /** Internal writer: the caller must hold the event lock throughout its authorization and save. */
    static function write_response($id,$uid,$data,$only_missing=false){
        if(!is_array($data) || !user_can($uid,'sdr_member')) return self::error('Réponse invalide.',403);
        if(!self::editable_event($id)) return self::error('Ce spectacle n’est pas ouvert aux réponses.',404);
        if(self::meta($id,'closed',false)) return self::error('Les réponses sont fermées. Contacte l’organisation.',409);
        global $wpdb;
        $old=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}sdr_responses WHERE event_id=%d AND user_id=%d",$id,$uid));
        if($only_missing && $old) return self::error('Ta réponse est déjà enregistrée. Pour la modifier, retrouve le spectacle dans les Coulisses.',409);
        $status=$data['availability']??''; $roles=$data['roles']??[];
        if(!in_array($status,$only_missing?['yes','no']:['yes','maybe','no','clear'],true) || !is_array($roles) || count(array_filter($roles,'is_string'))!==count($roles) || array_diff($roles,array_keys(self::ROLES))) return self::error('Réponse invalide.');
        if($status==='clear'){
            if($wpdb->delete($wpdb->prefix.'sdr_responses',['event_id'=>$id,'user_id'=>$uid])===false) return self::error('La réponse n’a pas pu être retirée.',500);
            delete_post_meta($id,'_sdr_manual_member_'.$uid);
            return ['saved'=>true];
        }
        $roles=$status==='no'?[]:array_values(array_unique($roles));
        if($status!=='no' && !$roles) return self::error('Choisis au moins un rôle.');
        if(array_diff($roles,self::profile($uid)['roles'])) return self::error('Ajoute d’abord ce rôle à ton profil.');
        $selected=$old && in_array($old->selected_role,$roles,true)?$old->selected_role:'';
        $ok=$wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->prefix}sdr_responses (event_id,user_id,availability,roles,selected_role,updated_at) VALUES (%d,%d,%s,%s,%s,%s) ON DUPLICATE KEY UPDATE availability=VALUES(availability),roles=VALUES(roles),selected_role=VALUES(selected_role),updated_at=VALUES(updated_at)",$id,$uid,$status,wp_json_encode($roles),$selected,current_time('mysql')));
        if($ok!==false) delete_post_meta($id,'_sdr_manual_member_'.$uid);
        return $ok===false?self::error('La réponse n’a pas pu être enregistrée.',500):['saved'=>true];
    }
    /** Record an agreed availability and selection without impersonating a member's survey response. */
    static function add_manual_member($req){
        $id=(int)$req['id'];
        return self::locked($id,function()use($req,$id){
            if(!self::editable_event($id)) return self::error('Spectacle introuvable.',404);
            $data=$req->get_json_params();
            if(!is_array($data) || !is_int($data['userId']??null) || $data['userId']<=0 || !is_string($data['role']??null) || !isset(self::ROLES[$data['role']])) return self::error('Membre ou rôle invalide.');
            if(($data['consent']??false)!==true) return self::error('Confirme que ce membre a donné son accord.');
            $uid=$data['userId'];$role=$data['role'];
            if(!in_array($uid,array_map('intval',array_column(self::planning_members(),'ID')),true) || !user_can($uid,'sdr_member')) return self::error('Choisis un membre « OK pour la scène ».',403);
            if(!in_array($role,self::profile($uid)['roles'],true)) return self::error('Ce rôle n’est pas renseigné dans le profil du membre.');
            global $wpdb;
            if($wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}sdr_responses WHERE event_id=%d AND user_id=%d",$id,$uid))) return self::error('Ce membre a déjà une réponse. Actualise la composition pour la consulter.',409);
            $count=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}sdr_responses WHERE event_id=%d AND selected_role=%s",$id,$role));
            if($count>=(int)self::meta($id,'capacity_'.$role,0)) return self::error('Toutes les places de ce rôle sont attribuées. Ajuste les besoins si nécessaire.',409);
            $key='_sdr_manual_member_'.$uid;
            $audit=['organizer'=>get_current_user_id(),'at'=>current_time('mysql'),'role'=>$role];
            if(!update_post_meta($id,$key,$audit)) return self::error('L’origine de l’ajout n’a pas pu être enregistrée.',500);
            $ok=$wpdb->insert($wpdb->prefix.'sdr_responses',['event_id'=>$id,'user_id'=>$uid,'availability'=>'yes','roles'=>wp_json_encode([$role]),'selected_role'=>$role,'updated_at'=>$audit['at']]);
            if($ok===false){delete_post_meta($id,$key);return self::error('Le membre n’a pas pu être ajouté à l’équipe.',500);}
            delete_post_meta($id,'_sdr_team_finalized_hash');
            return ['saved'=>true];
        });
    }
    static function select($req){
        $id=(int)$req['id']; if(!self::editable_event($id)) return self::error('Spectacle introuvable.',404);
        return self::locked($id,function()use($req,$id){global $wpdb; $d=$req->get_json_params(); $uid=absint($d['userId']??0); $role=$d['role']??'';
            if($role!=='' && !isset(self::ROLES[$role])) return self::error('Rôle invalide.');
            $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}sdr_responses WHERE event_id=%d AND user_id=%d",$id,$uid));
            if(!$row) return self::error('Ce membre n’a pas répondu.');
            if($role!=='' && (!in_array($row->availability,['yes','maybe'],true) || !in_array($role,json_decode($row->roles,true)?:[],true))) return self::error('Ce membre ne s’est pas proposé pour ce rôle.');
            $count=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}sdr_responses WHERE event_id=%d AND selected_role=%s AND user_id<>%d",$id,$role,$uid));
            if($role!=='' && $count>=(int)self::meta($id,'capacity_'.$role,0)) return self::error('Toutes les places de ce rôle sont attribuées.',409);
            if($role==='' && get_post_meta($id,'_sdr_manual_member_'.$uid,true)){
                if($wpdb->delete($wpdb->prefix.'sdr_responses',['id'=>$row->id])===false) return self::error('Le membre n’a pas pu être retiré.',500);
                delete_post_meta($id,'_sdr_manual_member_'.$uid);
            }elseif($wpdb->update($wpdb->prefix.'sdr_responses',['selected_role'=>$role,'updated_at'=>current_time('mysql')],['id'=>$row->id])===false) return self::error('La sélection n’a pas pu être enregistrée.',500);
            delete_post_meta($id,'_sdr_team_finalized_hash');
            return ['saved'=>true];
        });
    }
    static function team_signature($id,$rows){
        $selected=[];
        foreach($rows as $row) if($row['selected_role']!=='') $selected[]=['user_id'=>$row['user_id'],'selected_role'=>$row['selected_role']];
        if(!$selected) return '';
        usort($selected,static fn($a,$b)=>(int)$a['user_id']<=>(int)$b['user_id']);
        $details=self::event_email_details(get_post($id));
        return hash('sha256',wp_json_encode(['date'=>$details['date'],'venue'=>$details['venue'],'time'=>$details['time'],'call'=>$details['callTime'],'team'=>$details['team'],'selected'=>$selected]));
    }
    static function team_notified($id,$rows){
        $signature=self::team_signature($id,$rows);
        if(!$signature || !hash_equals((string)get_post_meta($id,'_sdr_team_notified_hash',true),$signature)) return false;
        $state=(array)get_post_meta($id,'_sdr_team_notification_state',true);
        if(($state['hash']??'')!==$signature) return false;
        $selected=array_column(array_filter($rows,static fn($row)=>$row['selected_role']!==''),'user_id');
        return !array_diff($selected,(array)($state['sent']??[])) && !array_intersect($selected,(array)($state['processing']??[]));
    }
    static function finalize_team($req){
        $id=(int)$req['id']; if(!self::editable_event($id)) return self::error('Spectacle introuvable.',404);
        return self::locked($id,function()use($req,$id){
            global $wpdb; $data=$req->get_json_params();
            if(!array_key_exists('notify',$data) || !is_bool($data['notify'])) return self::error('Choisis si les joueurs doivent être informés.');
            $rows=$wpdb->get_results($wpdb->prepare("SELECT user_id,selected_role FROM {$wpdb->prefix}sdr_responses WHERE event_id=%d AND selected_role<>'' ORDER BY user_id ASC",$id),ARRAY_A);
            if(!$rows) return self::error('Sélectionne au moins une personne avant de finaliser l’équipe.');
            $signature=self::team_signature($id,$rows);
            update_post_meta($id,'_sdr_team_finalized_hash',$signature);
            update_post_meta($id,'_sdr_team_finalized_at',current_time('mysql'));
            update_post_meta($id,'_sdr_team_finalized_by',get_current_user_id());
            if(!$data['notify']) return ['saved'=>true,'notified'=>0,'failed'=>0,'skipped'=>0,'silent'=>true,'teamNotified'=>self::team_notified($id,$rows)];
            $wasNotified=hash_equals((string)get_post_meta($id,'_sdr_team_notified_hash',true),$signature);
            $state=(array)get_post_meta($id,'_sdr_team_notification_state',true);
            if(($state['hash']??'')!==$signature) $state=['hash'=>$signature,'sent'=>[],'processing'=>[],'template'=>SDR_Email_Templates::snapshot('team')];
            if(!isset($state['template'])) $state['template']=SDR_Email_Defaults::snapshot('team');
            $sentIds=array_map('intval',(array)($state['sent']??[]));
            $processing=array_map('intval',(array)($state['processing']??[]));
            $notified=0; $failed=0; $uncertain=0; $skipped=[];
            foreach($rows as $row){
                $user=get_userdata((int)$row['user_id']); if(!$user) continue;
                if(!self::email_available($user)){ $skipped[]=$user->display_name; continue; }
                if(in_array($user->ID,$sentIds,true)) continue;
                if(in_array($user->ID,$processing,true)){ $uncertain++; continue; }
                $mail=SDR_Email_Templates::render_kind('team',$id,$user,['selected_role'=>$row['selected_role']],$state['template']);
                if(is_wp_error($mail)){ $failed++; continue; }
                // Save before transport: never resend automatically after an interrupted transmission.
                $processing[]=$user->ID; $state['processing']=$processing;
                if(!update_post_meta($id,'_sdr_team_notification_state',wp_slash($state))){ array_pop($processing); $failed++; continue; }
                if(SDR_Email_Templates::transport($user->user_email,$mail)){ $sentIds[]=$user->ID; $notified++; }
                else $failed++;
                $state['sent']=array_values(array_unique($sentIds));
                $state['processing']=array_values(array_diff($processing,[$user->ID]));
                if(!update_post_meta($id,'_sdr_team_notification_state',wp_slash($state))){ $uncertain++; continue; }
                $processing=$state['processing'];
            }
            if($failed===0 && $uncertain===0) update_post_meta($id,'_sdr_team_notified_hash',$signature);
            update_post_meta($id,'_sdr_team_notified_at',current_time('mysql'));
            $complete=self::team_notified($id,$rows);
            if($wasNotified && $notified===0 && $failed===0 && $uncertain===0) return ['saved'=>true,'notified'=>0,'failed'=>0,'uncertain'=>0,'skipped'=>count($skipped),'skippedNames'=>$skipped,'alreadyNotified'=>true,'teamNotified'=>$complete];
            return ['saved'=>true,'notified'=>$notified,'failed'=>$failed,'uncertain'=>$uncertain,'skipped'=>count($skipped),'skippedNames'=>$skipped,'teamNotified'=>$complete];
        });
    }
    static function event_settings($req){
        $id=(int)$req['id']; if(!self::editable_event($id)) return self::error('Spectacle introuvable.',404);
        return self::locked($id,function()use($req,$id){global $wpdb; $d=$req->get_json_params(); $caps=[];
            foreach(self::ROLES as $k=>$v){$n=$d['capacity'][$k]??null; if(!is_int($n)||$n<0||$n>30) return self::error('Les places doivent être comprises entre 0 et 30.'); $assigned=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}sdr_responses WHERE event_id=%d AND selected_role=%s",$id,$k)); if($n<$assigned) return self::error('Retire des sélections avant de réduire les places.'); $caps[$k]=$n;}
            foreach($caps as $k=>$v) update_post_meta($id,'_sdr_capacity_'.$k,$v); update_post_meta($id,'_sdr_closed',!empty($d['closed'])?1:0); delete_post_meta($id,'_sdr_team_finalized_hash'); return ['saved'=>true];
        });
    }
    static function agenda(){
        ob_start(); echo '<div class="public-agenda">'; $events=self::events();
        foreach($events as $i=>$p){ $e=self::event_data($p); $date=new DateTime($e['date']); $format=$e['format']; $detail=$e['venue'].' · '.($e['time']?str_replace(':','h',$e['time']):'Horaire à venir');if($e['intermissionSet'])$detail.=$e['intermission']?' · Avec entracte':' · Sans entracte';$title=$e['title'];echo '<a class="public-event" href="'.esc_url($e['url']).'"><div class="date-stamp"><span>'.esc_html(wp_date('M',$date->getTimestamp())).'</span><strong>'.esc_html($date->format('d')).'</strong><small>'.esc_html($date->format('Y')).'</small></div><div class="event-line-main"><span class="tag tag-'.($i%3).'">'.esc_html($format).'</span><h3>'.self::event_title($title).'</h3><p>'.esc_html($detail).'</p></div><span class="round-arrow" aria-label="Voir le spectacle">↗</span></a>'; }
        if(!$events) echo '<p>Les prochaines dates arrivent bientôt. On vous prépare de belles surprises.</p>';
        echo '</div>'; return ob_get_clean();
    }
    static function roster($attributes=[]){
        $attributes=wp_parse_args($attributes,['title'=>'La troupe au grand complet','layout'=>'cards','columns'=>3,'showDescription'=>true,'showLikes'=>true,'showDislikes'=>true,'includeOrganizers'=>true,'order'=>'name','excludedUserIds'=>[]]);
        $users=self::roster_users(!empty($attributes['includeOrganizers']));
        $excluded=array_fill_keys(array_map('absint',(array)$attributes['excludedUserIds']),true);
        $users=array_values(array_filter($users,static fn($user)=>empty($excluded[$user->ID])));
        if($attributes['order']==='random') shuffle($users);
        $layout=in_array($attributes['layout'],['cards','polaroid'],true)?$attributes['layout']:'cards';
        $columns=max(2,min(5,absint($attributes['columns'])));
        ob_start();
        echo '<section class="sdr-roster sdr-roster--'.esc_attr($layout).'" style="--sdr-roster-columns:'.$columns.'">';
        if(trim((string)$attributes['title'])!=='') echo '<h2 class="sdr-roster-title">'.esc_html($attributes['title']).'</h2>';
        if(!$users){echo '<p class="sdr-roster-empty">Les portraits se préparent en coulisses…</p></section>';return ob_get_clean();}
        $doodles=['✳','〰','☀','♫','↗','♡','♧','✦'];
        echo '<div class="sdr-roster-grid">';
        foreach($users as $index=>$user){
            $profile=self::profile($user->ID); $photo=$profile['photoId']?wp_get_attachment_image($profile['photoId'],'medium',false,['class'=>'sdr-roster-photo','loading'=>'lazy','alt'=>'Portrait de '.$user->display_name]):'<span class="sdr-roster-initial" aria-hidden="true">'.esc_html(mb_substr($user->display_name,0,1)).'</span>';
            $labels=array_map(static fn($key)=>self::ROLES[$key]??'',(array)$profile['roles']);$labels=array_values(array_filter($labels));
            $isOrganizer=in_array('sdr_organizer',$user->roles,true)||user_can($user,'sdr_organize');
            echo '<article class="sdr-roster-card"><div class="sdr-roster-image">'.$photo.'<span class="sdr-roster-doodle" aria-hidden="true">'.esc_html($doodles[$index%count($doodles)]).'</span></div><div class="sdr-roster-copy"><div class="sdr-roster-kicker">'.($isOrganizer?'ORGANISATION':'DANS LA TROUPE').'</div><h3>'.esc_html($user->display_name).'</h3>';
            if($labels) echo '<p class="sdr-roster-roles">'.esc_html(implode(' · ',$labels)).'</p>';
            if(!empty($attributes['showDescription']) && $profile['description']!=='') echo '<p class="sdr-roster-description">'.nl2br(esc_html($profile['description'])).'</p>';
            if(!empty($attributes['showLikes']) && $profile['likes']) echo '<div class="sdr-roster-tags sdr-roster-likes"><b>J’aime</b>'.esc_html(implode(' · ',$profile['likes'])).'</div>';
            if(!empty($attributes['showDislikes']) && $profile['dislikes']) echo '<div class="sdr-roster-tags sdr-roster-dislikes"><b>J’aime pas</b>'.esc_html(implode(' · ',$profile['dislikes'])).'</div>';
            echo '</div></article>';
        }
        echo '</div></section>'; return ob_get_clean();
    }
    static function roster_users($includeOrganizers=true){
        $roles=$includeOrganizers?['sdr_member','sdr_organizer']:['sdr_member'];
        $users=get_users(['role__in'=>$roles,'orderby'=>'display_name','order'=>'ASC','number'=>500]);
        if($includeOrganizers) foreach(get_users(['role'=>'administrator','orderby'=>'display_name','order'=>'ASC','number'=>200]) as $admin) if(get_user_meta($admin->ID,'sdr_roles',true)) $users[]=$admin;
        $unique=[];
        foreach($users as $user) if(!isset($unique[$user->ID]) && !get_user_meta($user->ID,'sdr_demo',true) && get_user_meta($user->ID,'sdr_roster_visible',true)) $unique[$user->ID]=$user;
        uasort($unique,static fn($a,$b)=>strnatcasecmp($a->display_name,$b->display_name));
        return array_values($unique);
    }
    static function roster_member_options(){
        return array_map(static fn($user)=>['id'=>(int)$user->ID,'name'=>$user->display_name,'organizer'=>in_array('sdr_organizer',$user->roles,true)||user_can($user,'sdr_organize')],self::roster_users(true));
    }
    static function app(){
        if(!self::member()) return '<div class="login-callout"><h2>Bienvenue dans les coulisses.</h2><p>Cet espace est réservé aux membres de la troupe.</p><a class="button primary" href="'.esc_url(wp_login_url(SDR_Settings::workspace_url())).'">Se connecter →</a></div>';
        wp_enqueue_script('sdr-event-reminders',plugins_url('assets/event-reminders.js',__FILE__),[], '1.16.0',true);
        wp_enqueue_script('sdr-documentation',plugins_url('assets/documentation.js',__FILE__),[], '1.10.0',true);
        wp_enqueue_script('sdr-app',plugins_url('assets/app.js',__FILE__),['sdr-event-reminders','sdr-documentation'], '1.17.7',true);
        $facebook = get_page_by_path('connexion-facebook');
        $facebook_url = $facebook && $facebook->post_status === 'publish' && has_shortcode($facebook->post_content, 'sdr_facebook') ? get_permalink($facebook) : '';
        wp_add_inline_script('sdr-app','window.SDR='.wp_json_encode(['api'=>rest_url('sdr/v1/'),'nonce'=>wp_create_nonce('wp_rest'),'home'=>home_url('/'),'facebookUrl'=>$facebook_url,'logo'=>SDR_Settings::identity()['logo'],'identity'=>SDR_Settings::identity(),'admin'=>admin_url(),'relances'=>class_exists('SDR_Relances') && SDR_Relances::allowed()?SDR_Relances::workspace_url():'','adminLogin'=>add_query_arg('sdr_admin','1',wp_login_url(admin_url(),true)),'logout'=>html_entity_decode(wp_logout_url(home_url('/')),ENT_QUOTES,'UTF-8')]).';','before');
        return '<div id="sdr-app"><div class="app-loading"><span class="loading-star">✳</span><p>On ouvre les coulisses…</p></div></div><noscript>Active JavaScript pour gérer tes disponibilités.</noscript>';
    }
    static function facebook(){
        if(!self::member()) return '<p>Connecte-toi d’abord à ton compte membre.</p>';
        if(!class_exists('NextendSocialLogin') || !isset(NextendSocialLogin::$enabledProviders['facebook'])) return '<p>Facebook n’est pas encore activé. La connexion WordPress reste disponible.</p><p>L’organisation doit renseigner l’application Meta dans Réglages → Nextend Social Login.</p>';
        return '<p>Associe ton compte Facebook à ton compte de la troupe. Tu pourras ensuite utiliser le bouton Facebook sur la page de connexion.</p>'.do_shortcode('[nextend_social_login provider="facebook" link="1" unlink="1"]');
    }
    static function import_report(){
        if(!current_user_can('manage_options'))return; $counts=get_option('sdr_import_completed',[]);echo '<div class="wrap"><h1>Import du tableur SDR</h1><p>Source lue le 9 octobre 2026. Le tableur original n’a pas été modifié.</p><h2>Éléments importés</h2><pre>'.esc_html(wp_json_encode($counts,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)).'</pre><h2>Points à vérifier</h2><ul>';foreach(get_option('sdr_import_issues',[]) as $issue)echo '<li>• '.esc_html($issue).'</li>';echo '</ul><h2>Anciennes réponses (archive privée)</h2><p>Les réponses nommées ont été reprises sur les dates correspondantes de 2026–2027 à ta demande. Les lignes sans prénom sont conservées ici sans attribution.</p><div style="overflow:auto"><table class="widefat striped">';$archive=get_option('sdr_source_archive',[]);foreach($archive['rows']??[] as $i=>$row){echo '<tr><th>'.($i+1).'</th>';for($c=0;$c<51;$c++)echo '<td>'.esc_html($row[$c]??'').'</td>';echo '</tr>';}echo '</table></div></div>';
    }
}
require_once __DIR__.'/editor.php';
require_once __DIR__.'/reminders/class-sdr-event-reminders.php';
require_once __DIR__.'/emails/class-sdr-email-templates.php';
require_once __DIR__.'/documentation/class-sdr-documentation.php';
require_once __DIR__.'/relances/class-sdr-relances.php';
SDR_Relances::boot();
SDR_Event_Reminders::boot();
SDR_Coulisses::boot();
register_activation_hook(__FILE__,['SDR_Coulisses','activate']);
