<?php use Pep\Ir; use Pep\Type; use Pep\Target; require __DIR__ . '/irfuzz.php';
// the code that is emitted for calls 2 and 257, with all 16 mixes of the four flags; qemu shows what arrives
$bad=0; foreach([2,257] as $nr) for($c=0;$c<16;$c++){ $fl=0x80000|($c&1?0x4000:0)|($c&2?0x8000:0)|($c&4?0x10000:0)|($c&8?0x20000:0);
 $g=new G; $m=new F($g,'main',[]); $p=$m->i(); $m->s(new Ir\StaticText($p,"/nowhere\0")); $s=$m->call('@and',[$p,$m->k(-1)]); $sixteen=$m->k(16); $a=$m->i(); $m->s(new Ir\Calculate($a,Pep\Operator::Add,$s,$sixteen,$g->pos(),true));
 $args=$nr===2?[$a,$m->k($fl),$m->k(0),$m->k(0),$m->k(0),$m->k(0)]:[$m->k(-100),$a,$m->k($fl),$m->k(0),$m->k(0),$m->k(0)];
 $m->call('@syscall',[$m->k($nr),...$args]); $m->b->ending=new Ir\ReturnValue(null);
 file_put_contents('flags.arm',Target::Arm64->image([$m->r],'t.pep')); chmod('flags.arm',0700); $o=shell_exec(QEMU.' -strace ./flags.arm 2>&1');
 preg_match('/openat\((.*?)\)/',$o,$f); $e=[]; if($c&1)$e[]='O_DIRECT'; if($c&4)$e[]='O_DIRECTORY'; if($c&8)$e[]='O_NOFOLLOW'; $got=array_values(array_filter(['O_DIRECT','O_DIRECTORY','O_NOFOLLOW','O_LARGEFILE'],fn($n)=>preg_match("/\b$n\b/",$f[1]??''))); if($got!==$e||!isset($f[1])){ $bad++; echo dechex($fl),' ',$f[1]??$o,"\n"; } }
echo "flags wrong $bad of 32\n"; exit($bad === 0 ? 0 : 1); unlink('flags.arm');
