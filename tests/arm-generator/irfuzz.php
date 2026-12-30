<?php
// Random IR, straight through both back ends. usage: irfuzz.php seed count
require __DIR__ . '/../../src/autoload.php';
use Pep\Ir; use Pep\Type; use Pep\Operator; use Pep\Comparison; use Pep\Position; use Pep\Target; use Pep\Layout;
set_error_handler(function($n,$m,$f,$l){ throw new ErrorException("$m $f:$l"); });
ini_set('memory_limit','600M');
define('QEMU', getenv('PEP_EMULATOR') ?: (getenv('HOME') . '/.local/opt/qemu/aarch64/usr/bin/qemu-aarch64-static'));
if (!is_executable(QEMU)) { fwrite(STDOUT, "ARM generator checks skipped: set PEP_EMULATOR\n"); return; }
const HEAP = Layout::STACK_START + 1048576;
const INTS=[0,1,-1,2,3,7,8,10,31,32,63,64,65,127,128,255,256,4094,4095,4096,4097,-4095,-4096,-4097,8191,65535,65536,0xfff000,0x1000000,0x7fffffff,0x80000000,-0x80000000,-0x80000001,0xffffffff,0x100000000,PHP_INT_MAX,PHP_INT_MIN,PHP_INT_MAX-1,PHP_INT_MIN+1,0x5555555555555555,-256,-257,1000,10000000000,3037000500,-3037000500,4611686018427387904,-4611686018427387904];
const FLOATS=[0.0,-0.0,1.0,-1.0,0.5,-0.5,0.49999999999999994,1.5,2.5,-2.5,1e300,-1e300,1e-300,5e-324,INF,-INF,NAN,9223372036854775807.0,-9223372036854775808.0,9223372036854774784.0,-9223372036854777856.0,4503599627370497.5,4503599627370495.5,4503599627370497.0,9007199254740993.0,0.1,3.14159,-2147483648.5,1e18];
function pick(array $a){ return $a[mt_rand(0,count($a)-1)]; }
function fbits(float $f): int { return unpack('P',pack('E',$f)===''?'':pack('e',$f))[1]; }
final class G {
  public array $routines=[]; public int $pos=1; public bool $stops; public int $size;
  public array $sigs=[]; public int $fn=0;
  function pos(): Position { $p=$this->pos++; $m=mt_rand(0,9); return $m==0 ? new Position($p,3,'lib.pep',true) : ($m==1? new Position($p,4,'other.pep') : new Position($p,mt_rand(1,99))); }
  function rint(): int { return match(mt_rand(0,4)) { 0,1,2=>pick(INTS), 3=>mt_rand(-5000,5000), 4=>(mt_rand()<<33)^(mt_rand()<<11)^mt_rand() }; }
  function rfloat(): int { return mt_rand(0,3) ? fbits(pick(FLOATS)) : fbits(mt_rand(-100000,100000)/mt_rand(1,999)); }
}
final class F {
  public Ir\Routine $r; public Ir\Block $b; public array $ints=[]; public array $floats=[]; public bool $rt; public int $depth=0; public array $muts=[];
  public ?int $heap=null; public int $inLoop=0;
  function __construct(public G $g, string $name, array $params, bool $itself=false) {
    $this->r=new Ir\Routine($name,$g->pos()); $this->rt=$name[0]==='@';
    $this->b=new Ir\Block(0); $this->r->blocks[]=$this->b;
    foreach($params as $p){ $v=$this->r->add($p); if($p===Type::float()) $this->floats[]=$v; else $this->ints[]=$v; }
    $this->r->parameters=count($params);
    if($itself){ $v=$this->r->add(Type::int()); $this->r->itself=$v; $w=$this->i(); $this->s(new Ir\Load($w,$v,8)); $this->ints[]=$w; }
  }
  function s(Ir\Step $s){ $this->b->steps[]=$s; }
  function i(): int { return $this->r->add(Type::int()); }
  function f(): int { return $this->r->add(Type::float()); }
  function k(int $n): int { $v=$this->i(); $this->s(new Ir\Constant($v,$n)); return $v; }
  function vk(int $n, bool $float=false): int { $v=$float?$this->f():$this->i(); $this->s(new Ir\Constant($v,$n)); if(mt_rand(0,1)) $this->s(new Ir\Constant($v,$n)); return $v; }
  function block(): Ir\Block { $b=new Ir\Block(count($this->r->blocks)); $this->r->blocks[]=$b; return $b; }
  function int(): int { if(!$this->ints||mt_rand(0,3)==0) { $v=$this->vk($this->g->rint()); if (mt_rand(0,2)==0) $this->ints[]=$v; return $v; } return mt_rand(0,2)? $this->ints[max(0,count($this->ints)-1-mt_rand(0,5))] : pick($this->ints); }
  function float(): int { if(!$this->floats||mt_rand(0,3)==0) { $v=$this->vk($this->g->rfloat(),true); if (mt_rand(0,2)==0) $this->floats[]=$v; return $v; } return pick($this->floats); }
  function dst(): int { return ($this->muts && mt_rand(0,3)==0) ? pick($this->muts) : $this->newi(); }
  function newi(): int { return $this->i(); }
  function call(string $f, array $a, bool $res=true, bool $float=false): ?int { $v=$res?($float?$this->f():$this->i()):null; $this->s(new Ir\Call($v,$f,$a)); return $v; }
  function heap(): int { return $this->k(HEAP); }
  function step(){
    $g=$this->g; $p=$g->pos();
    switch(mt_rand(0,33)){
      case 0: case 1: case 2: case 3: case 4: case 5: case 6: case 7:
        $op=pick(Operator::cases()); $l=$this->int(); $r=$this->int(); $un=!$g->stops;
        if(!$g->stops || mt_rand(0,30)) {
          if($op===Operator::ShiftLeft||$op===Operator::ShiftRight){ $r=$this->vk(mt_rand(0,63)); if(!$this->rt&&!$g->stops) $un=(bool)mt_rand(0,1); }
          if($op===Operator::Divide||$op===Operator::Remainder){ // never by zero; -1 only for %
            $n=$g->rint(); if($n===0||($n===-1&&$op===Operator::Divide)) $n=pick([2,3,7,8,10,1000,4096,-2,-7,0x7fffffff,0x80000000]); $r=$this->vk($n); if(mt_rand(0,3)==0){ $c=$this->i(); $this->s(new Ir\Copy($c,$r)); $r=$c; } }
        }
        $d=$this->dst(); $this->s(new Ir\Calculate($d,$op,$l,$r,$p,$un)); $this->ints[]=$d; break;
      case 8: case 9: case 10:
        $op=pick([Operator::Add,Operator::Subtract,Operator::Multiply,Operator::Divide]); $l=$this->float(); $r=$this->float();
        if($op===Operator::Divide && (!$g->stops||mt_rand(0,9))){ do $n=$g->rfloat(); while(($n&PHP_INT_MAX)===0); $r=$this->vk($n,true); }
        $d=$this->f(); $this->s(new Ir\Calculate($d,$op,$l,$r,$p)); $this->floats[]=$d; break;
      case 11: case 12: $d=$this->i(); $fl=mt_rand(0,1); $this->s(new Ir\Compare($d,pick(Comparison::cases()),$fl?$this->float():$this->int(),$fl?$this->float():$this->int())); $this->ints[]=$d; break;
      case 13: $d=$this->i(); $v=$g->stops&&mt_rand(0,4)==0?$this->float():$this->vk(fbits(pick([0.0,-0.0,1.99,-1.99,-9223372036854775808.0,9223372036854774784.0,5e-324,1e18,-0.5])),true); $this->s(new Ir\ToInt($d,$v,$p)); $this->ints[]=$d; break;
      case 14: $fl=mt_rand(0,3)==0; $d=$fl?$this->f():$this->dst(); $this->s(new Ir\Copy($d,$fl?$this->float():$this->int())); $fl?$this->floats[]=$d:$this->ints[]=$d; break;
      case 15: $this->ints[]=$this->call(pick(['@and','@or','@xor','@fold','@high']),[$this->int(),$this->int()]); break;
      case 16: $this->ints[]=$this->call(pick(['@shift_right','@double']),[$this->int(),mt_rand(0,1)?$this->k(mt_rand(0,63)):$this->int()]); break;
      case 17: $n=$g->rint(); $this->ints[]=$this->call('@log2',[$this->vk($n===0?1:$n)]); break;
      case 18: $by=$g->rint(); if($by===0)$by=3; $hi = $by>0? mt_rand(0,min($by-1,2000000)) : $g->rint()&PHP_INT_MAX; if($by<0 && $hi>=($by&PHP_INT_MAX)&&false)$hi=0; $this->ints[]=$this->call('@divide',[$this->vk($hi),$this->int(),$this->vk($by)]); break;
      case 19: $f=pick(['@float_of','@float_negate','@float_abs','@float_sqrt','@float_round','@float_floor','@float_ceil']); $this->floats[]=$this->call($f,[$f==='@float_of'?$this->int():$this->float()],true,true); break;
      case 20: case 21: // memory
        $off=pick([0,1,7,8,16,255,256,257,4088,4095,4096,32760,32761,32768,40000,-1,-8,-256,-257,-4096,100000]);
        $a=$this->vk(HEAP+200000); $w=mt_rand(0,1)?'':'_byte'; $args=[$a,$this->int()]; if(mt_rand(0,1)) $args[]=$this->k($off);
        $this->call("@store$w",$args,false); $args2=[$a]; if(isset($args[2])) $args2[]=$args[2]; $w=mt_rand(0,1)?$w:'_byte';
        $this->ints[]=$this->call("@load$w",$args2); break;
      case 22: $a=$this->vk(HEAP+400000); $i=$this->vk(mt_rand(-20,6000)); $this->call('@set_item',[$a,$i,$this->int()],false); $this->ints[]=$this->call('@item',[$a,$i]); break;
      case 23: $w=mt_rand(0,1)?$this->k(52):$this->vk(52); $this->call('@set',[$w,$this->int()],false); $this->ints[]=$this->call('@get',[$w]); break;
      case 24: // bytes
        $a=$this->vk(HEAP+500000+mt_rand(0,20)); $n=mt_rand(0,3)?mt_rand(0,70):mt_rand(0,300); $b=$this->vk(HEAP+501000+mt_rand(0,20));
        $this->call('@fill',[$a,$this->vk(pick([0,65,34,92,31,32,127,255,128,321])),$this->vk($n+16)],false);
        if($n) $this->call('@store_byte',[$a,$this->vk(pick([1,34,92,31,32,127,200])),$this->k(mt_rand(0,$n-1))],false);
        $this->call('@copy',[$b,$a,$this->vk($n)],false);
        if($n&&mt_rand(0,1)) $this->call('@store_byte',[$b,$this->vk(77),$this->k(mt_rand(0,$n+3))],false);
        $this->ints[]=$this->call('@equal',[$a,$b,$this->vk($n)]);
        $this->ints[]=$this->call('@find_byte',[$b,$this->vk(pick([1,34,77,200,255,511])),$this->vk($n)]);
        $this->ints[]=$this->call('@find_escape',[$b,$this->vk($n)]); $this->ints[]=$this->call('@find_control',[$b,$this->vk($n)]);
        if($n>40){ $this->call('@copy',[$b,$this->k(0)&&false?:$this->vk(HEAP+501020+mt_rand(1,9)),$this->vk($n)],false); $this->ints[]=$this->call('@load',[$b]); }
        break;
      case 25: $this->s(new Ir\PrintValue($this->int(),pick([Type::int(),Type::int(),Type::bool()]))); break;
      case 26: $v=$this->i(); $n=pick([0,1,5,40,4090,5000]); $this->s(new Ir\StaticText($v,str_repeat(chr(mt_rand(97,122)),$n))); $this->s(new Ir\PrintValue($v,Type::string())); break;
      case 27: { // build and load
        $list=(bool)mt_rand(0,1); $n=mt_rand(0,3)?mt_rand($list?0:1,9):mt_rand(1,700); $vals=[]; for($i=0;$i<$n;$i++) $vals[]=mt_rand(0,3)?$this->int():$this->float();
        $v=$this->i(); $this->s(mt_rand(0,1)?new Ir\Build($v,$list,$vals):new Ir\BuildOwned($v,$list,$vals)); $this->built($v,$list,$n); break; }
      case 28: case 29: case 30: $this->callfn(); break;
      case 31: $m=$this->i(); $this->s(new Ir\Mark($m)); $x=$this->call('@scratch',[$this->vk(mt_rand(0,9000))]); $this->ints[]=$x; $this->s(new Ir\Release($m)); break;
      case 32: $v=$this->i(); $this->s(new Ir\StaticWord($v,$g->rint())); $this->ints[]=$x=$this->i(); $this->s(new Ir\Load($x,$v,0)); if(mt_rand(0,3)==0){$q=$this->i(); $this->s(new Ir\PlaceText($q,$p)); $this->s(new Ir\PrintValue($q,Type::string()));} break;
      case 33: // address of a variable
        $v=$this->i(); $this->s(new Ir\Copy($v,$this->int())); $a=$this->i(); $this->s(new Ir\AddressOf($a,$v,[])); $this->s(new Ir\Store($a,$this->int(),$v)); $w=$this->i(); $this->s(new Ir\Copy($w,$v)); $this->ints[]=$w; break;
    }
  }
  function built(int $v,bool $list,int $n){
    $g=$this->g;
    if($n==0&&!$g->stops) return;
    if($list){ $ix=$this->vk($g->stops&&mt_rand(0,8)==0?pick([$n,-1,$n+1,PHP_INT_MIN,PHP_INT_MAX]):mt_rand(0,max(0,$n-1))); $d=$this->i(); $pp=$g->pos();
      if(mt_rand(0,1)) $this->s(new Ir\LoadItem($d,$v,$ix,$pp)); else { $a=$this->i(); $this->s(new Ir\AddressOf($a,$v,[[$ix,$pp]])); $this->s(new Ir\Store($a,$this->int(),$v)); $this->s(new Ir\Load($d,$a,0)); }
      $this->ints[]=$d; }
    else { $o=mt_rand(0,$n-1); $d=mt_rand(0,3)?$this->i():$this->f(); if(mt_rand(0,1)) $this->s(new Ir\Load($d,$v,$o*8)); else { $a=$this->i(); $this->s(new Ir\AddressOf($a,$v,[$o])); $this->s(new Ir\Load($d,$a,0)); }
      if($this->r->types[$d]===Type::float()) $this->floats[]=$d; else $this->ints[]=$d;
      // nested struct{list}
      $l=$this->i(); $this->s(new Ir\Build($l,true,[$this->int(),$this->int(),$this->int()])); $o=mt_rand(0,3)?0:600; $vals=array_fill(0,$o+1,$l); $q=$this->i(); $this->s(new Ir\Build($q,false,$vals)); $a=$this->i(); $this->s(new Ir\AddressOf($a,$q,[$o,[$this->vk(mt_rand(0,2)),$g->pos()]])); $d=$this->i(); $this->s(new Ir\Load($d,$a,0)); $this->ints[]=$d; }
  }
  function callfn(){
    $g=$this->g; if(!$g->sigs) return; $s=pick($g->sigs); if($this->inLoop&&mt_rand(0,2)) return; $a=[]; foreach($s['p'] as $t) $a[]=$t===Type::float()?$this->float():$this->int();
    $d=$s['r']===Type::float()?$this->f():$this->i();
    if($s['itself']){ $w=$this->i(); $this->s(new Ir\FunctionAddress($w,$s['n'],true)); $cd=$this->i(); $this->s(new Ir\Load($cd,$w,0)); $c=$this->i(); $this->s(new Ir\Build($c,false,[$cd,$this->int()])); $this->s(new Ir\CallValue($d,$c,$a,true)); }
    else switch(mt_rand(0,2)) { case 0: $this->s(new Ir\Call($d,$s['n'],$a)); break; case 1: $w=$this->i(); $this->s(new Ir\FunctionAddress($w,$s['n'],true)); $this->s(new Ir\CallValue($d,$w,$a,true)); break; case 2: $w=$this->i(); $this->s(new Ir\FunctionAddress($w,$s['n'])); $this->s(new Ir\CallValue($d,$w,$a)); }
    if($s['r']===Type::float()) $this->floats[]=$d; else $this->ints[]=$d;
  }
  function run(int $n){
    while($n-->0){
      $c=mt_rand(0,24);
      if($c==0&&$this->depth<3){ // diamond; values made inside do not escape, muts do
        $si=$this->ints;$sf=$this->floats; $m=[]; for($i=mt_rand(1,3);$i--;){ $v=$this->i(); $this->s(new Ir\Copy($v,$this->int())); $m[]=$v; } $sm=$this->muts; array_push($this->muts,...$m); $si=[...$si,...$m];
        $from=$this->b; $k=mt_rand(0,2); $x=$k==1?$this->float():$this->int(); $y=$k==1?$this->float():$this->int(); $cmp=pick(Comparison::cases());
        $this->depth++; $save=[$this->ints,$this->floats];
        $then=$this->b=$this->block(); $this->run(mt_rand(1,8)); $te=$this->b; [$this->ints,$this->floats]=[$si,$sf];
        $else=$this->b=$this->block(); $this->run(mt_rand(1,8)); $ee=$this->b; [$this->ints,$this->floats]=[$si,$sf];
        $end=$this->b=$this->block(); $te->ending=new Ir\Jump($end); $ee->ending=new Ir\Jump($end); $this->depth--;
        if(mt_rand(0,1)) [$then,$else]=[$else,$then];
        $from->ending=$k==2?new Ir\Branch($x,$then,$else):new Ir\BranchCompare($cmp,$x,$y,$then,$else);
        $this->muts=$sm;
      } elseif($c==1&&$this->depth<2){ // loop
        $si=$this->ints;$sf=$this->floats; $i=$this->i(); $this->s(new Ir\Constant($i,0)); $m=$this->i(); $this->s(new Ir\Copy($m,$this->int())); $sm=$this->muts; $this->muts[]=$m; $si[]=$m;
        $lim=$this->vk(mt_rand(1,4)); $from=$this->b; $head=$this->b=$this->block(); $from->ending=new Ir\Jump($head); $h=count($this->r->blocks)-1;
        $body=$this->b=$this->block(); $this->depth++; $this->inLoop++; $this->ints=$si; $this->run(mt_rand(1,8)); $this->inLoop--; $this->depth--;
        $one=$this->k(1); $this->s(new Ir\Calculate($i,Operator::Add,$i,$one,$this->g->pos())); $last=$this->b; $last->ending=new Ir\Jump($head);
        $out=$this->b=$this->block(); $head->ending=new Ir\BranchCompare(Comparison::Less,$i,$lim,$body,$out); $this->r->loops[]=[0,$h,count($this->r->blocks)-1];
        $this->ints=[...$si,$i]; $this->floats=$sf; $this->muts=$sm;
      } else $this->step();
    }
  }
  function show(){ foreach(array_slice(array_unique($this->ints),-mt_rand(1,40)) as $v) $this->s(new Ir\PrintValue($v,Type::int())); foreach(array_slice(array_unique($this->floats),-12) as $v) $this->pf($v); }
  // the sign of a nan differs between the processors: print it as one number
  function pf(int $v){ $d=$this->i(); $this->s(new Ir\Compare($d,Comparison::Equal,$v,$v)); $x=$this->i(); if(getenv('NANBITS')) { $this->s(new Ir\PrintValue($v,Type::int())); return; }
    $z=$this->k(0); $neg=$this->i(); $this->s(new Ir\Calculate($neg,Operator::Subtract,$z,$d,$this->g->pos(),true)); $o=$this->call('@load',[$this->tmp($v)]); $r=$this->call('@and',[$o,$neg]); $this->s(new Ir\PrintValue($r,Type::int())); }
  function tmp(int $v): int { $a=$this->vk(HEAP+100); $this->call('@store',[$a,$v],false); return $a; }
}
function helpers(G $g){
  foreach(['@own','@own_growing'] as $n){ $f=new F($g,$n,[Type::int()]); $r=$f->call('@scratch',[0]); if($n==='@own_growing') $f->call('@store',[$r,$f->k(0)],false); // trash the registers a call may change
    $f->b->ending=new Ir\ReturnValue($r); $g->routines[]=$f->r; }
  $f=new F($g,'@release',[Type::int()]); $f->call('@set',[$f->k(0),0],false); $f->b->ending=new Ir\ReturnValue(null); $g->routines[]=$f->r;
}
function program(int $seed, bool $stops, int $size): array {
  mt_srand($seed); $g=new G; $g->stops=$stops;
  $nf=mt_rand(0,4);
  for($i=0;$i<$nf;$i++){
    $p=[]; for($k=mt_rand(0,2)?mt_rand(0,7):mt_rand(7,14);$k--;) $p[]=mt_rand(0,3)?Type::int():Type::float();
    $itself=mt_rand(0,2)==0; $name=(mt_rand(0,3)==0?'@r':'f').$i; $f=new F($g,$name,$p,$itself); $f->run(mt_rand(1,(int)($size/2)));
    $rf=(bool)mt_rand(0,1); if(mt_rand(0,4)==0) $f->show();
    $f->b->ending=new Ir\ReturnValue($rf?$f->float():$f->int()); $g->routines[]=$f->r; $g->sigs[]=['n'=>$name,'p'=>$p,'r'=>$rf?Type::float():Type::int(),'itself'=>$itself];
  }
  $f=new F($g,'main',[]);
  $f->call('@set',[$f->k(0),$f->k(HEAP+1048576)],false); $f->call('@set',[$f->k(48),$f->k(HEAP+30000000)],false);
  $f->run($size); $f->show(); $f->b->ending=$stops&&mt_rand(0,3)==0? (function() use($f,$g){ $t=$f->i(); $f->s(new Ir\StaticText($t,'said')); return new Ir\Stop($t,$g->pos()); })() : new Ir\ReturnValue(null);
  helpers($g);
  return [$f->r,...$g->routines];
}
function go(string $file): array { $cmd=str_ends_with($file,'.arm')?['sh','-c','timeout 20 '.QEMU.' '.$file.' | head -c 3000000']:['sh','-c','timeout 20 '.$file.' | head -c 3000000']; $p=proc_open($cmd,[1=>['pipe','w'],2=>['file',"$file.err",'w']],$pipes); $o=stream_get_contents($pipes[1]); $s=proc_close($p); $s=strlen($o)>=3000000?99:0; return [$o,file_get_contents("$file.err"),$s]; }
if (basename($argv[0]) === 'irfuzz.php') {
$dir='/dev/shm/peptest-armgen-'.getmypid(); mkdir($dir); register_shutdown_function(fn()=>exec('rm -rf '.escapeshellarg($dir)));
$from=(int)$argv[1]; $n=(int)$argv[2]; $size=(int)($argv[3]??40); $bad=0; $stat=[]; $steps=[];
for($s=$from;$s<$from+$n;$s++){
  $stops=$s%2===0; $chk=$s%5===0;
  try { $r=program($s,$stops,$size); $x=Target::X86->image($r,'t.pep',null,$chk); $a=Target::Arm64->image($r,'t.pep',null,$chk); } catch(Throwable $e){ echo "seed $s: ",get_class($e),' ',$e->getMessage(),"\n"; if(++$bad>8) break; continue; }
  foreach($r as $q) foreach($q->blocks as $b){ foreach($b->steps as $t){ $k=(new ReflectionClass($t))->getShortName().($t instanceof Ir\Call&&$t->function[0]==='@'?$t->function:'').($t instanceof Ir\Calculate?$t->operator->value:''); $steps[$k]=($steps[$k]??0)+1;} $k=(new ReflectionClass($b->ending))->getShortName(); $steps[$k]=($steps[$k]??0)+1; }
  file_put_contents("$dir/x",$x); file_put_contents("$dir/p.arm",$a); chmod("$dir/x",0700); chmod("$dir/p.arm",0700);
  $o=go("$dir/x"); $q=go("$dir/p.arm"); $stat[$o[2]]=($stat[$o[2]]??0)+1;
  if($o!==$q){ echo "seed $s DIFF status $o[2] $q[2]\n"; $l=explode("\n",$o[0].$o[1]); $m=explode("\n",$q[0].$q[1]); foreach($l as $i=>$t) if($t!==($m[$i]??null)){ echo "  line $i/",count($l),": x86 ",substr($t,0,120)," arm ",substr($m[$i]??'-',0,120),"\n"; break; } if(++$bad>8) break; }
}
ksort($steps); echo "done $n bad $bad statuses ",json_encode($stat),"\n",json_encode($steps),"\n";
exit($bad === 0 ? 0 : 1);
}
