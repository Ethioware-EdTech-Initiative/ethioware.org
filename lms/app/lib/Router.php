<?php
declare(strict_types=1);

namespace Lms;

final class Router
{
    /** @var array<int,array{0:string,1:string,2:callable,3:string}> */
    private array $routes = [];

    /** @param string $guard public | user | learner | staff:role,role */
    public function add(string $method, string $pattern, callable $handler, string $guard = 'learner'): void
    {
        $this->routes[] = [$method, $pattern, $handler, $guard];
    }

    /** @return array{handler:callable,params:string[],guard:string}|null|false false = path exists but not for this method */
    public function match(string $method, string $path): array|null|false
    {
        $pathMatched = false;
        foreach ($this->routes as [$m, $pattern, $handler, $guard]) {
            $regex = '#^' . preg_replace('#\{(\w+)\}#', '([^/]+)', $pattern) . '/?$#';
            if (preg_match($regex, $path, $mm)) {
                $pathMatched = true;
                if ($m === $method || ($m === 'GET' && $method === 'HEAD')) {
                    array_shift($mm);
                    return ['handler' => $handler, 'params' => array_map('urldecode', $mm), 'guard' => $guard];
                }
            }
        }
        return $pathMatched ? false : null;
    }
}
