<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Type: application/json; charset=utf-8');
function reply(int $status, mixed $body=null): never {
 http_response_code($status);
 if($body!==null) echo json_encode($body,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
 exit;
}
function rpc(mixed $id,mixed $result=null,?array $error=null): never {
 reply(200,['jsonrpc'=>'2.0','id'=>$id]+($error===null?['result'=>$result]:['error'=>$error]));
}
function b64(string $s): string {
 if($s==='' || !preg_match('/^[A-Za-z0-9_-]+$/D',$s)) throw new RuntimeException('encoding');
 $v=base64_decode(strtr($s,'-_','+/'),true);
 if($v===false) throw new RuntimeException('encoding');
 return $v;
}
function authenticated(string $jwt,array $c): bool {
 try {
  $parts=explode('.',$jwt);
  if(count($parts)!==3 || strlen($jwt)>16384) return false;
  [$h,$p,$s]=$parts;
  $head=json_decode(b64($h),true,16,JSON_THROW_ON_ERROR);
  $claims=json_decode(b64($p),true,16,JSON_THROW_ON_ERROR);
  if(($head['alg']??null)!=='RS256' || isset($head['crit'])) return false;
  if(openssl_verify($h.'.'.$p,b64($s),$c['oauth_public_key'],OPENSSL_ALGO_SHA256)!==1) return false;
  $now=time(); $aud=$claims['aud']??null;
  return ($claims['iss']??null)===$c['oauth_issuer']
    && ($claims['sub']??null)===$c['oauth_allowed_sub']
    && ($aud===$c['resource_url'] || (is_array($aud)&&in_array($c['resource_url'],$aud,true)))
    && is_int($claims['exp']??null) && $claims['exp']>$now
    && is_int($claims['iat']??null) && $claims['iat']<=$now+30
    && (!isset($claims['nbf']) || (is_int($claims['nbf']) && $claims['nbf']<=$now))
    && is_string($claims['scope']??null) && in_array('payme:read',explode(' ',$claims['scope']),true);
 } catch(Throwable) {return false;}
}
function pick(array $a,array $keys):array{
 $out=[]; foreach($keys as $k) if(array_key_exists($k,$a) && (is_scalar($a[$k])||$a[$k]===null)) $out[$k]=$a[$k]; return $out;
}
function project(string $endpoint,array $d):array {
 if(!isset($d['items'])||!is_array($d['items'])||!array_is_list($d['items'])) throw new RuntimeException('Invalid provider response');
 if($endpoint==='get-sellers'){
  if(count($d['items'])!==1) throw new RuntimeException('Seller not unique');
  $s=$d['items'][0]; $w=$s['seller_wallets']['ILS']??null;
  if(!is_int($w['wallet_total']??null)||!is_int($w['wallet_releasable']??null)) throw new RuntimeException('Wallet unavailable');
  return ['currency'=>'ILS','amount_unit'=>'agorot','total'=>$w['wallet_total'],'releasable'=>$w['wallet_releasable'],'pending'=>$w['wallet_total']-$w['wallet_releasable']]+pick($s,['seller_active','seller_approved','seller_withdrawal_plan','seller_withdrawal_date']);
 }
 $fields=[
 'get-sales'=>['sale_payme_code','transaction_id','sale_created','sale_status','sale_currency','sale_price','sale_price_after_fees','sale_paid_date','sale_release_date','sale_error_code'],
 'get-subscriptions'=>['sub_payme_code','subscription_id','sub_created','sub_start_date','sub_prev_date','sub_next_date','sub_status','sub_iteration_type','sub_currency','sub_price','sub_iterations_completed','sub_iterations_left','sub_paid'],
 'get-withdrawals'=>['withdrawal_payme_code','withdrawal_created','withdrawal_currency','withdrawal_total','withdrawal_source','withdrawal_is_reconciled','masav_reference_code'],
 'get-future-withdrawals'=>['start_time','end_time','created_at','withdrawable','source','total','withdrawal_payme_code']
 ];
 if(!isset($fields[$endpoint])) throw new RuntimeException('Not permitted');
 return ['amount_unit'=>'minor currency units','items_count'=>count($d['items']),'items'=>array_map(fn($i)=>pick($i,$fields[$endpoint]),$d['items'])]+($endpoint==='get-future-withdrawals'?pick($d,['currency','withdrawal_plan']):[]);
}
function payme(string $endpoint,int $page,array $c):array {
 $sort=['get-sales'=>'sale_created','get-subscriptions'=>'sub_created','get-withdrawals'=>'withdrawal_created'];
 if(!isset($sort[$endpoint])&&!in_array($endpoint,['get-sellers','get-future-withdrawals'],true)) throw new RuntimeException('Not allowed');
 $body=['seller_payme_id'=>$c['seller_id']];
 if($endpoint==='get-future-withdrawals') $body+=['currency'=>'ILS','limit'=>7];
 elseif(isset($sort[$endpoint])) $body+=['page'=>$page,'page_size'=>50,'items_order_by_column'=>$sort[$endpoint],'items_order_by_direction'=>'desc'];
 $base=$c['environment']==='live'?'https://live.payme.io/api/':'https://sandbox.payme.io/api/';
 $h=curl_init($base.$endpoint);
 curl_setopt_array($h,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($body,JSON_THROW_ON_ERROR),CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
 $raw=curl_exec($h);$status=curl_getinfo($h,CURLINFO_RESPONSE_CODE);curl_close($h);
 if(!is_string($raw)||$status<200||$status>=300||strlen($raw)>8000000) throw new RuntimeException('Provider unavailable');
 $d=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
 if(($d['status_code']??null)!==0) throw new RuntimeException('Provider rejected request');
 return project($endpoint,$d);
}
if(defined('PAYME_MCP_TEST')) return;
$path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH);
if($path==='/health') reply(200,['status'=>'ok','runtime'=>'PHP','version'=>'0.2.0']);
try{
 $file=getenv('PAYME_MCP_CONFIG')?:dirname(__DIR__).'/payme-mcp-config.php';
 $real=realpath($file);$root=realpath($_SERVER['DOCUMENT_ROOT']??__DIR__);
 if(!$real||!$root||str_starts_with($real,$root.'/')||$real===$root) throw new RuntimeException('Config must be outside web root');
 $c=require $real;
 foreach(['seller_id','environment','resource_url','oauth_issuer','oauth_allowed_sub','oauth_public_key'] as $k) if(!is_string($c[$k]??null)||$c[$k]==='') throw new RuntimeException('Missing config');
 if(!in_array($c['environment'],['live','sandbox'],true)||!preg_match('~^https://[A-Za-z0-9.-]+/mcp$~D',$c['resource_url'])||!str_starts_with($c['oauth_issuer'],'https://')) throw new RuntimeException('Invalid config');
 $key=openssl_pkey_get_public($c['oauth_public_key']);$details=$key?openssl_pkey_get_details($key):false;
 if(!$details||$details['type']!==OPENSSL_KEYTYPE_RSA||$details['bits']<2048) throw new RuntimeException('Invalid RSA key');
}catch(Throwable){reply(503,['error'=>'Service not configured']);}
$origin=substr($c['resource_url'],0,-4);
if(in_array($path,['/.well-known/oauth-protected-resource','/.well-known/oauth-protected-resource/mcp'],true)){
 reply(200,['resource'=>$c['resource_url'],'authorization_servers'=>[$c['oauth_issuer']],'scopes_supported'=>['payme:read'],'bearer_methods_supported'=>['header']]);
}
if($path!=='/mcp') reply(404,['error'=>'Not found']);
if(isset($_SERVER['HTTP_ORIGIN']) && $_SERVER['HTTP_ORIGIN']!==$origin) reply(403,['error'=>'Origin not allowed']);
$auth=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
if(!preg_match('/^Bearer ([^\s]+)$/iD',$auth,$m)||!authenticated($m[1],$c)){
 header('WWW-Authenticate: Bearer resource_metadata="'.$origin.'/.well-known/oauth-protected-resource/mcp", scope="payme:read"');
 reply(401,['error'=>'unauthorized']);
}
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){header('Allow: POST');reply(405);}
if(!str_starts_with(strtolower($_SERVER['CONTENT_TYPE']??''),'application/json')) reply(415);
$raw=file_get_contents('php://input',false,null,0,65537);
if(!is_string($raw)||strlen($raw)>65536) reply(413);
try{$req=json_decode($raw,false,32,JSON_THROW_ON_ERROR);}catch(Throwable){rpc(null,null,['code'=>-32700,'message'=>'Parse error']);}
if(!is_object($req)||($req->jsonrpc??null)!=='2.0'||!is_string($req->method??null)) rpc(null,null,['code'=>-32600,'message'=>'Invalid request']);
$method=$req->method;$id=$req->id??null;
if(!property_exists($req,'id')) reply(202);
if(!is_int($id)&&!is_string($id)) rpc(null,null,['code'=>-32600,'message'=>'Invalid id']);
$p=$req->params??(object)[];
if(!is_object($p)) rpc($id,null,['code'=>-32602,'message'=>'Invalid params']);
$defs=[
 'payme_balance'=>['get-sellers','Read ILS wallet balance and withdrawal plan',false],
 'payme_future_withdrawals'=>['get-future-withdrawals','Read expected payouts',false],
 'payme_withdrawal_history'=>['get-withdrawals','Read payout history; does not prove receipt by bank',true],
 'payme_sales'=>['get-sales','Read sales without buyer or card details',true],
 'payme_subscriptions'=>['get-subscriptions','Read subscriptions without buyer or card details',true]
];
if($method==='initialize'){
 $versions=['2025-03-26','2025-06-18','2025-11-25'];
 $v=$p->protocolVersion??'';
 rpc($id,['protocolVersion'=>in_array($v,$versions,true)?$v:'2025-11-25','capabilities'=>['tools'=>(object)[]],'serverInfo'=>['name'=>'Aharon PayMe PHP','version'=>'0.2.0']]);
}
if($method==='ping') rpc($id,(object)[]);
if($method==='tools/list'){
 $tools=[];foreach($defs as $name=>$d) $tools[]=['name'=>$name,'description'=>$d[1],'inputSchema'=>['type'=>'object','properties'=>$d[2]?['page'=>['type'=>'integer','minimum'=>1,'maximum'=>1000]]:(object)[],'additionalProperties'=>false],'annotations'=>['readOnlyHint'=>true,'destructiveHint'=>false,'openWorldHint'=>true]];
 rpc($id,['tools'=>$tools]);
}
if($method==='tools/call'){
 $name=$p->name??null;$args=$p->arguments??(object)[];
 if(!is_string($name)||!isset($defs[$name])||!is_object($args)) rpc($id,null,['code'=>-32602,'message'=>'Unknown tool or invalid arguments']);
 $d=$defs[$name];$page=$args->page??1;
 if(!is_int($page)||$page<1||$page>1000||array_diff(array_keys((array)$args),$d[2]?['page']:[])) rpc($id,null,['code'=>-32602,'message'=>'Invalid page or arguments']);
 try{$result=payme($d[0],$page,$c);rpc($id,['content'=>[['type'=>'text','text'=>json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]]]);}
 catch(Throwable){rpc($id,['isError'=>true,'content'=>[['type'=>'text','text'=>'PayMe query failed. No funds moved.']]]);}
}
rpc($id,null,['code'=>-32601,'message'=>'Method not found']);
