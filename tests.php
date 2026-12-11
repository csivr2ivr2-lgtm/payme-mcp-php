<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('PAYME_MCP_TEST',true);
require __DIR__.'/index.php';
function check(bool $x):void{if(!$x)throw new RuntimeException('test failed');}
$r=project('get-sellers',['items'=>[['seller_wallets'=>['ILS'=>['wallet_total'=>5327,'wallet_releasable'=>3794]],'secret'=>'x']]]);
check($r['pending']===1533&&!isset($r['secret']));
check(project('get-sales',['items'=>[['sale_price'=>900,'buyer_card'=>'x']]])['items']===[['sale_price'=>900]]);
try{project('get-sellers',['items'=>[]]);throw new LogicException('expected error');}catch(RuntimeException){}
$key=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
$pub=openssl_pkey_get_details($key)['key'];
$c=['oauth_public_key'=>$pub,'oauth_issuer'=>'https://issuer.example','oauth_allowed_sub'=>'owner','resource_url'=>'https://mcp.example/mcp'];
$enc=fn($x)=>rtrim(strtr(base64_encode($x),'+/','-_'),'=');
$make=function($claims)use($enc,$key){$p=$enc(json_encode(['alg'=>'RS256'])).'.'.$enc(json_encode($claims));openssl_sign($p,$s,$key,OPENSSL_ALGO_SHA256);return $p.'.'.$enc($s);};
$claims=['iss'=>$c['oauth_issuer'],'sub'=>'owner','aud'=>$c['resource_url'],'iat'=>time(),'exp'=>time()+60,'scope'=>'payme:read'];
check(authenticated($make($claims),$c));
check(!authenticated($make(array_replace($claims,['sub'=>'other'])),$c));
check(!authenticated($make(array_replace($claims,['exp'=>time()-1])),$c));
check(!authenticated($make(array_replace($claims,['aud'=>'other'])),$c));
echo "PHP tests passed\n";
