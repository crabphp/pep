<?php // every operator on every pair of edge values, in every operand shape, each in a guarded call
use Pep\Ir; use Pep\Type; use Pep\Operator; use Pep\Comparison; use Pep\Position; use Pep\Target; use Pep\Layout;
require __DIR__ . '/irfuzz.php';
$dir='/dev/shm/peptest-armgen-m'.getmypid(); mkdir($dir); register_shutdown_function(fn()=>exec('rm -rf '.escapeshellarg($dir)));
$cases=[];
foreach([...INTS,-7,-10,9,100,2147483646,4611686018427387903] as $x) foreach([...INTS,-7,-10,9,100] as $y) { foreach(Operator::cases() as $op) for($sh=0;$sh<4;$sh++) $cases[]=['i',$op,$x,$y,$sh]; foreach(Comparison::cases() as $c) $cases[]=['c',$c,$x,$y,mt_rand(0,3)]; }
foreach(FLOATS as $x) foreach(FLOATS as $y) { foreach([Operator::Add,Operator::Subtract,Operator::Multiply,Operator::Divide] as $op) for($sh=0;$sh<4;$sh++) $cases[]=['f',$op,fbits($x),fbits($y),$sh]; foreach(Comparison::cases() as $c) for($sh=0;$sh<4;$sh++) $cases[]=['fc',$c,fbits($x),fbits($y),$sh]; }
foreach([...FLOATS,1.9999999999999998,-9223372036854775807.0,-1.9,9.3e18,-9.3e18,4294967296.5] as $x) $cases[]=['t',null,fbits($x),0,2];
echo count($cases)," cases\n"; $bad=0; $sum=[0,0];
foreach(array_chunk($cases,1500) as $ci=>$chunk){
  $g=new G; $g->stops=true; $rs=[]; $m=new F($g,'main',[]);
  $m->call('@set',[$m->k(46),$m->k(HEAP)],false);
  foreach($chunk as $i=>[$k,$op,$x,$y,$sh]){
    $f=new F($g,"c$i",[Type::int()]); $fl=$k[0]==='f'||$k==='t';
    $mk=function(int $n,bool $var) use($f,$fl){ $v=$fl?$f->f():$f->i(); $f->s(new Ir\Constant($v,$n)); if($var) $f->s(new Ir\Constant($v,$n)); return $v; };
    $a=$mk($x,(bool)($sh&1)); $b=$mk($y,(bool)($sh&2)); $p=new Position($i+1,1);
    if($k==='i'||$k==='f'){ $d=$k==='f'?$f->f():$f->i(); $f->s(new Ir\Calculate($d,$op,$a,$b,$p)); if($k==='f') $f->pf($d); else $f->s(new Ir\PrintValue($d,Type::int())); $f->b->ending=new Ir\ReturnValue(0); }
    elseif($k==='t'){ $d=$f->i(); $f->s(new Ir\ToInt($d,$a,$p)); $f->s(new Ir\PrintValue($d,Type::int())); $f->b->ending=new Ir\ReturnValue(0); }
    else { $d=$f->i(); $f->s(new Ir\Compare($d,$op,$a,$b)); $f->s(new Ir\PrintValue($d,Type::int())); $h=$f->b; $n1=$f->b=$f->block(); $q=$f->k(5); $f->s(new Ir\PrintValue($q,Type::int())); $n1->ending=new Ir\ReturnValue(0); $n2=$f->b=$f->block(); $n2->ending=new Ir\ReturnValue(0); $t=$i&1; $h->ending=new Ir\BranchCompare($op,$a,$b,$t?$n1:$n2,$t?$n2:$n1); }
    $g->routines[]=$f->r; $w=$m->i(); $m->s(new Ir\FunctionAddress($w,"c$i")); $m->call('@guarded',[$w,$m->vk($i)]);
  }
  $z=$m->k(39); $m->call('@syscall',[$z,$z,$z,$z,$z,$z,$z]);
  $m->b->ending=new Ir\ReturnValue(null); $r=[$m->r,...$g->routines];
  $o=[]; foreach(['x'=>Target::X86,'p.arm'=>Target::Arm64] as $n=>$t){ file_put_contents("$dir/$n",$t->image($r,'t.pep')); chmod("$dir/$n",0700); $o[]=go("$dir/$n"); }
  $sum[0]+=substr_count($o[0][0],"\n"); $sum[1]+=substr_count($o[0][1],"\n");
  if($o[0]!==$o[1]){ $bad++; echo "chunk $ci DIFF\n"; foreach([0,1] as $j){ $l=explode("\n",$o[0][$j]); $n=explode("\n",$o[1][$j]); foreach($l as $q=>$t) if($t!==($n[$q]??null)){ echo " $j line $q x86 $t arm ",$n[$q]??'-',"\n"; break; } } }
}
echo "bad chunks $bad, lines out $sum[0], stops $sum[1]\n"; exit($bad === 0 ? 0 : 1);
