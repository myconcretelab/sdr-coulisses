<?php
/** wp eval-file tests/member-management.php — .local only; invitations intercepted. */
if (!defined('WP_CLI') || !WP_CLI || !str_ends_with((string) wp_parse_url(home_url(), PHP_URL_HOST), '.local')) throw new RuntimeException('Installation .local uniquement.');
require_once ABSPATH.'wp-admin/includes/user.php';
$created=[]; $mails=[]; $checks=0; $original=get_current_user_id();
$assert=static function($ok,$message) use (&$checks){if(!$ok) throw new RuntimeException($message);$checks++;};
$mail_filter=static function($pre,$mail) use (&$mails){$mails[]=$mail;return true;};
$rest=static function($method,$path,$body=null){$request=new WP_REST_Request($method,'/sdr/v1/'.$path);if($body!==null){$request->set_header('Content-Type','application/json');$request->set_body(wp_json_encode($body));}return rest_do_request($request);};
add_filter('pre_wp_mail',$mail_filter,PHP_INT_MAX,2);
try{
    $suffix=strtolower(wp_generate_password(12,false,false));
    foreach(['org'=>'sdr_organizer','plain'=>'sdr_member','admin'=>'administrator','subscriber'=>'subscriber'] as $key=>$role){
        $id=wp_insert_user(['user_login'=>'member-test-'.$key.'-'.$suffix,'user_pass'=>wp_generate_password(32),'user_email'=>'member-test-'.$key.'-'.$suffix.'@example.org','role'=>$role]);
        if(is_wp_error($id)) throw new RuntimeException($id->get_error_message());
        $created[$key]=$id;
    }
    $body=['name'=>'Camille Essai','email'=>'camille-'.$suffix.'@example.org','phone'=>'06 12 34 56 78','roles'=>['joueur','mc'],'stageOptIn'=>true,'invite'=>false];
    wp_set_current_user(0);$assert($rest('GET','members')->get_status()===401,'Visiteur sans accès à la liste');
    wp_set_current_user($created['plain']);$assert($rest('POST','members',$body)->get_status()===403,'Membre sans droit de création');
    wp_set_current_user($created['org']);
    $assert($rest('POST','members',array_replace($body,['roles'=>['administrator']]))->get_status()===400,'Rôle inconnu refusé');
    $assert($rest('POST','members',array_replace($body,['invite'=>'true']))->get_status()===400,'Invitation non booléenne refusée');
    $response=$rest('POST','members',$body);$assert($response->get_status()===200,'Création autorisée pour l’organisation');
    $member=$response->get_data();$created['new']=$member['id'];
    $assert(get_userdata($member['id'])->roles===['sdr_member'] && $member['roles']===['joueur','mc'] && $member['stageOptIn'] && $member['phone']===$body['phone'],'Compte et profil créés avec rôle WordPress restreint');
    $assert(count($mails)===0,'Aucun email quand invitation décochée');
    $invited_body=array_replace($body,['name'=>'Alex Invitation','email'=>'alex-'.$suffix.'@example.org','invite'=>true]);
    $invited=$rest('POST','members',$invited_body);
    $assert($invited->get_status()===200,'Second compte créé avec invitation');
    $created['invited']=$invited->get_data()['id'];
    $assert(count($mails)===1 && $mails[0]['to']===$invited_body['email'],'Invitation envoyée à la création sur demande');
    $list=$rest('GET','members')->get_data();$assert(in_array($member['id'],array_column($list,'id'),true) && !in_array($created['admin'],array_column($list,'id'),true),'Liste limitée aux membres');
    $assert($rest('POST','members',$body)->get_status()===400,'Adresse déjà utilisée refusée');
    foreach(['admin','org','subscriber'] as $key)$assert($rest('POST','members/'.$created[$key],$body)->get_status()===404,'Compte non membre protégé : '.$key);
    $change=array_replace($body,['name'=>'Camille Modifiée','roles'=>['dj'],'stageOptIn'=>false,'invite'=>true]);
    $updated=$rest('POST','members/'.$member['id'],$change);
    $assert($updated->get_status()===200 && $updated->get_data()['roles']===['dj'] && !$updated->get_data()['stageOptIn'],'Membre modifié par l’organisation');
    $assert(count($mails)===2 && $mails[1]['to']===$body['email'],'Invitation envoyée après création sur demande');
    $assert($rest('POST','members/'.$member['id'],array_replace($change,['invite'=>false]))->get_status()===200 && count($mails)===2,'Enregistrement suivant sans invitation');
    wp_set_current_user($created['plain']);$assert($rest('POST','members/'.$member['id'],$change)->get_status()===403,'Membre sans droit de modification');
    WP_CLI::success($checks.' vérifications de gestion des membres réussies.');
}finally{
    foreach($created as $id)wp_delete_user($id);
    wp_set_current_user($original);remove_filter('pre_wp_mail',$mail_filter,PHP_INT_MAX);
}
