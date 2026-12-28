<?php
require __DIR__ . '/support/translation-stubs.php';
$fixture = sys_get_temp_dir().'/ct-docs-private-'.bin2hex(random_bytes(8));
mkdir($fixture,0700);
define('ABSPATH', $fixture.'/public/wordpress/');
define('COMMUNITY_TOUR_PRIVATE_MEDIA_DIR', $fixture.'/private');
register_shutdown_function(static function() use ($fixture) {
 $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
 foreach($files as $file){$file->isDir()&&!$file->isLink()?rmdir($file->getPathname()):unlink($file->getPathname());}
 rmdir($fixture);
});
// Convert through a GD stand-in for WordPress's image editor, so no cwebp binary is needed.
define('COMMUNITY_TOUR_MEDIA_CONVERTER', 'wp');
define('ARRAY_A', 'ARRAY_A'); unset($_SERVER['DOCUMENT_ROOT']);
class WP_Error { private $c; private $m; private $d; function __construct($c='',$m='',$d=array()){ $this->c=$c; $this->m=$m; $this->d=$d;} function get_error_code(){return $this->c;} function get_error_message(){return $this->m;} function get_error_data(){return $this->d;} }
function is_wp_error($v){return $v instanceof WP_Error;}
function wp_normalize_path($p){return str_replace('\\','/',$p);}
function wp_unslash($v){return $v;}
function apply_filters($h,$v){return $v;}
function wp_mkdir_p($p){return is_dir($p)||mkdir($p,0700,true);}
function trailingslashit($p){return rtrim($p,'/\\').'/';}
function sanitize_file_name($v){return preg_replace('/[^a-zA-Z0-9._-]/','-',$v);}
function sanitize_title($v){return trim(preg_replace('/[^a-z0-9_-]+/i','-',strtolower((string)$v)),'-');}
function sanitize_key($v){return preg_replace('/[^a-z0-9_-]/','',strtolower((string)$v));}
function sanitize_mime_type($v){return strtolower(trim((string)$v));}
function sanitize_text_field($v){return trim((string)$v);}
function sanitize_textarea_field($v){return trim((string)$v);}
function wp_json_encode($v){return json_encode($v);}
function wp_generate_uuid4(){return 'uuid-'.bin2hex(random_bytes(8));}
function wp_generate_password($n=8,$special=false,$extra=false){return substr(bin2hex(random_bytes(12)),0,$n);}
function current_time($type){return date('Y-m-d H:i:s');}
function wp_upload_dir(){return array('basedir'=>ABSPATH.'wp-content/uploads','baseurl'=>'https://example.test/wp-content/uploads','error'=>'');}
function rest_url($p=''){return 'https://example.test/wp-json/'.ltrim($p,'/');}
function add_query_arg($q,$u){return $u.(strpos($u,'?')===false?'?':'&').http_build_query($q);}
function esc_url_raw($v){return (string)$v;}
function wp_next_scheduled($h){return false;}
function wp_schedule_single_event($t,$h){return true;}
function wp_clear_scheduled_hook($h){return true;}
function wp_cache_delete($k,$g=''){return true;}
function wp_image_editor_supports($args){return function_exists('imagewebp');}
class FakeImageEditor { private $image; function __construct($path){$this->image=imagecreatefromstring(file_get_contents($path));} function set_quality($q){return true;} function get_size(){return array('width'=>imagesx($this->image),'height'=>imagesy($this->image));} function resize($w,$h,$crop){$ratio=min($w/imagesx($this->image),$h/imagesy($this->image));$this->image=imagescale($this->image,max(1,(int)round(imagesx($this->image)*$ratio)));return true;} function save($path,$mime){imagewebp($this->image,$path);return array('path'=>$path)+$this->get_size();} }
function wp_get_image_editor($path){return new FakeImageEditor($path);}
$options=array();
function get_option($k,$d=array()){global $options; return array_key_exists($k,$options)?$options[$k]:$d;}
function update_option($k,$v,$autoload=false){global $options; $options[$k]=$v; return true;}
class FakeDB { public $prefix='wp_'; public $row; public $before_update=null; public function prepare($q,...$args){ if(count($args)===1&&is_array($args[0]))$args=$args[0]; foreach($args as $a){$replacement=is_int($a)?(string)$a:"'".addslashes((string)$a)."'"; $q=preg_replace('/%[dsf]/',$replacement,$q,1);} return $q; } public function get_var($q){if(strpos($q,'GET_LOCK')!==false)return 1;if(strpos($q,'RELEASE_LOCK')!==false)return 1;return 0;} public function get_row($q,$type=null){return $this->row;} public function update($table,$data,$where,$formats=array(),$where_formats=array()){ if($this->before_update){$hook=$this->before_update;$this->before_update=null;$hook($this);} foreach($where as $key=>$value){if((string)($this->row[$key]??'')!==(string)$value)return 0;} $this->row=array_merge($this->row,$data); return 1;} public function get_results($q,$type=null){return array();} }
mkdir(ABSPATH,0700,true); global $wpdb; $wpdb=new FakeDB();
require_once __DIR__.'/../includes/services/class-media-storage.php';
class Community_Tour_Docs_Service { public static function protected_media_url($id,$request=null,$tour=0,$profile='original'){ return 'https://example.test/wp-json/docs-media/'.$id.'?profile='.rawurlencode($profile); } }
require_once __DIR__.'/../includes/services/class-docs-media-derivative-service.php';
$driver=new Community_Tour_Protected_Local_Media_Storage(); $ready=$driver->ensure_ready(); if(is_wp_error($ready)) throw new RuntimeException('root '.$ready->get_error_code());
$src=$fixture.'/source.jpg'; $image=imagecreatetruecolor(1800,1200); imagefill($image,0,0,imagecolorallocate($image,0,0,128)); imagejpeg($image,$src); imagedestroy($image); $stored=$driver->store($src,'docs/tour_7/original.jpg',false); if(is_wp_error($stored))throw new RuntimeException('store');
$wpdb->row=array('id'=>42,'scope'=>'tour','tour_id'=>7,'placeholder_id'=>'hero','storage_key'=>$stored['key'],'file_url'=>'','mime_type'=>'image/jpeg','derivative_status'=>'','derivative_registry'=>'','derivative_error'=>'');
$options['community_tour_docs_media_derivative_queue']=array('42'=>array('media_id'=>42,'queued_at'=>time(),'attempts'=>0,'force'=>false,'not_before'=>0,'revision_token'=>'r1'));
$stats=Community_Tour_Docs_Media_Derivative_Service::process_queue(1,20,false,false); if(!$stats['ready'])throw new RuntimeException('not ready '.json_encode($stats));
$registry=json_decode($wpdb->row['derivative_registry'],true); if(empty($registry['source_sha256'])||empty($registry['recipe_version']))throw new RuntimeException('identity');
if(isset($registry['profiles']['thumb']['url'])||empty($registry['profiles']['thumb']['storage_key']))throw new RuntimeException('registry leak');
$thumb=$driver->resolve($registry['profiles']['thumb']['storage_key']); if(is_wp_error($thumb)||!is_file($thumb))throw new RuntimeException('thumb');
$size=getimagesize($thumb); if($size[0] >= 1800)throw new RuntimeException('not smaller'); if(strpos($thumb,ABSPATH)!==false||strpos(wp_normalize_path($thumb),'docs-derivatives/tour_7/42/')===false)throw new RuntimeException('wrong location '.$thumb);
// Windows has no POSIX permission bits.
$posix=PHP_OS_FAMILY!=='Windows';
if($posix&&(fileperms($thumb)&0777)!==0600)throw new RuntimeException('file mode '.decoct(fileperms($thumb)&0777));
$dir=dirname($thumb); if($posix&&(fileperms($dir)&0777)!==0700)throw new RuntimeException('dir mode '.decoct(fileperms($dir)&0777));
$enriched=Community_Tour_Docs_Media_Derivative_Service::enrich_media_item($wpdb->row); if(strpos($enriched['thumb_url'],'profile=thumb')===false||empty($enriched['derivative_profiles']))throw new RuntimeException('enrich');
$delivery=new Community_Tour_Docs_Media_Delivery_Service(new class($wpdb){ private $db; function __construct($db){$this->db=$db;} function find_by_id($id){return $this->db->row;} },new Community_Tour_Docs_Media_Preparation_Service());
$p_variant=$delivery->resolve_media_path($wpdb->row,'thumb'); if(is_wp_error($p_variant)||wp_normalize_path($p_variant)!==wp_normalize_path(realpath($thumb)))throw new RuntimeException('delivery variant');
$row_no_card=$wpdb->row; $registry_no_card=json_decode($row_no_card['derivative_registry'],true); unset($registry_no_card['profiles']['card']); $row_no_card['derivative_registry']=json_encode($registry_no_card); $p_fallback=$delivery->resolve_media_path($row_no_card,'card'); if(is_wp_error($p_fallback)||wp_normalize_path($p_fallback)!==wp_normalize_path(realpath($stored['path'])))throw new RuntimeException('delivery fallback');
$invalid=$delivery->resolve_media_path($wpdb->row,'invalid'); if(!is_wp_error($invalid)||$invalid->get_error_code()!=='invalid_docs_media_profile')throw new RuntimeException('invalid profile');
$snapshot=$wpdb->row;
$wpdb->before_update=static function($db){$db->row['storage_key']='new-upload.jpg';$db->row['derivative_registry']='';};
$commit=new ReflectionMethod(Community_Tour_Docs_Media_Derivative_Service::class,'update_derivative_state');
$raced=$commit->invoke(null,42,'ready','',$registry,$snapshot);
if(!is_wp_error($raced)||$wpdb->row['derivative_registry']!=='')throw new RuntimeException('stale publication overwrote a source replacement');
$wpdb->row=$snapshot;
$cleaned=Community_Tour_Docs_Media_Derivative_Service::cleanup_media_item(42,$wpdb->row); if(is_wp_error($cleaned)||file_exists($thumb))throw new RuntimeException('cleanup');
$wpdb->row['storage_key']='missing-source.jpg';
$options['community_tour_docs_media_derivative_queue']=array('42'=>array('media_id'=>42,'queued_at'=>time(),'attempts'=>0,'not_before'=>0,'revision_token'=>'dry'));
$before_row=$wpdb->row;$before_options=$options;
$dry=Community_Tour_Docs_Media_Derivative_Service::process_queue(1,20,true,false);
if($wpdb->row!==$before_row||$options!==$before_options)throw new RuntimeException('dry-run changed persistent state');
echo "Protected Docs derivative processing, delivery, permissions and cleanup checks passed.\n";
