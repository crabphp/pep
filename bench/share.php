<?php
final class Post { public function __construct(public string $title, public string $body) {} }
$body = '';
for ($i = 0; $i < 500; $i++) { $body .= 'some words of a post '; }
$posts = [];
for ($i = 0; $i < 100; $i++) { $posts[] = new Post("post {$i}", $body); }
$size = 0;
for ($round = 0; $round < 2000; $round++) {
    $page = [];
    for ($i = 0; $i < 20; $i++) { $page[] = $posts[($round + $i) % count($posts)]; }
    foreach ($page as $post) { $size += strlen($post->body); }
}
echo $size, "\n";
