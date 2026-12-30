<?php // every raw operation alone in a function, with eight other parameters alive across it: is x30 saved, is anything clobbered; and which emit BL
use Pep\Ir; use Pep\Type; use Pep\Operator; use Pep\Position; use Pep\Target; use Pep\Runtime; require __DIR__ . '/irfuzz.php';
$dir='/dev/shm/peptest-armgen-l'.getmypid(); mkdir($dir); register_shutdown_function(fn()=>exec('rm -rf '.escapeshellarg($dir)));
$A=HEAP+5000; $arg=['@scratch'=>[24],'@item'=>[$A,3],'@set_item'=>[$A,3,77],'@load'=>[$A],'@load_shared'=>[$A],'@load_byte'=>[$A+1],'@load_byte_shared'=>[$A+1],'@store'=>[$A,-5],'@store_shared'=>[$A,-5],'@store_byte'=>[$A,-5],'@store_byte_shared'=>[$A,-5],'@copy'=>[$A+100,$A,40],'@fill'=>[$A,65,40],'@equal'=>[$A,$A+1,20],'@find_byte'=>[$A,3,40],'@find_escape'=>[$A,40],'@find_control'=>[$A,40],'@swap_if'=>[$A,0,9],'@flush'=>[],'@log2'=>[4096],'@get'=>[53],'@set'=>[53,8],'@divide'=>[5,7,1<<40],'@syscall'=>[39+63,0,0,0,0,0,0],'@float_of'=>[-3]];
$ok=0; $n=0; foreach(Runtime::RAW as $fn=>[$c,$res]) { if(in_array($fn,['@guarded','@guarded_value','@switch','@no_memory','@stop','@leave','@signal_end'])) continue;
 $x=$arg[$fn]??($c===1?[fbits(6.25)]:[0x123456789abcdef,37]);
 foreach([false,true] as $alone){ $g=new G; $g->stops=false; $f=new F($g,'t',array_fill(0,12,Type::int())); $r=$f->call($fn,array_slice([0,1,2,3,4,5,6],0,$c),$res); $s=$r??7; if($r!==null){}
 for($i=0;$i<12;$i++){ $q=$f->i(); $f->s(new Ir\Calculate($q,$i%2?Operator::Add:Operator::Xor,$s,$i,$g->pos(),true)); $s=$q; } if(!$alone) $f->s(new Ir\PrintValue($s,Type::int())); $f->b->ending=new Ir\ReturnValue($s);
 $m=new F($g,'main',[]); $m->call('@set',[$m->k(0),$m->k(HEAP+1048576)],false); $m->call('@set',[$m->k(48),$m->k(HEAP+30000000)],false);
 $as=[]; for($i=0;$i<12;$i++) $as[]=$m->k($x[$i]??1000003*$i); $d=$m->call('t',$as); $e=$m->call('t',$as); $m->s(new Ir\PrintValue($d,Type::int())); $m->s(new Ir\PrintValue($e,Type::int())); $h=$m->call('@load',[$m->k($A)]); $m->s(new Ir\PrintValue($h,Type::int())); $m->b->ending=new Ir\ReturnValue(null);
 $rr=[$m->r,$f->r]; $o=[]; foreach(['x'=>Target::X86,'p.arm'=>Target::Arm64] as $k=>$t){ file_put_contents("$dir/$k",$t->image($rr,'t.pep')); chmod("$dir/$k",0700); $o[]=go("$dir/$k"); } $n++; if($o[0]===$o[1]) $ok++; else echo "$fn DIFF ",json_encode($o),"\n"; } }
echo "$ok of $n same\n";
