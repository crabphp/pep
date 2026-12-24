<?php
final class Request { public function __construct(public string $path, public array $parts = []) {} }
function describe(Request $request): string { return "hello {$request->path} " . count($request->parts); }
$total = 0;
$last = new Request('none');
for ($i = 0; $i < 500000; $i++) {
    $parts = explode(' ', "GET /users/{$i} HTTP");
    $request = new Request($parts[1], $parts);
    $request->parts[] = "x{$i}";
    $before = $last;
    $last = $request;
    $total += strlen(describe($request)) + strlen($before->path);
}
echo $total, "\n";
