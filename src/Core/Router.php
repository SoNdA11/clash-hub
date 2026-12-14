<?php
declare(strict_types=1);

namespace App\Core;

use App\Auth\Auth;
use App\Domain\Role;

final class Router
{
    /** @var list<array{0:string,1:string,2:array,3:array}> */
    private array $routes = [];

    /**
     * @param array{0:class-string,1:string} $handler
     * @param array{auth?:bool, role?:Role} $options auth defaults to true
     */
    public function add(string $method, string $pattern, array $handler, array $options = []): void
    {
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>\d+)', $pattern) . '$#';
        $this->routes[] = [$method, $regex, $handler, $options];
    }

    public function get(string $p, array $h, array $o = []): void    { $this->add('GET', $p, $h, $o); }
    public function post(string $p, array $h, array $o = []): void   { $this->add('POST', $p, $h, $o); }
    public function patch(string $p, array $h, array $o = []): void  { $this->add('PATCH', $p, $h, $o); }
    public function put(string $p, array $h, array $o = []): void    { $this->add('PUT', $p, $h, $o); }
    public function delete(string $p, array $h, array $o = []): void { $this->add('DELETE', $p, $h, $o); }

    public function dispatch(Request $request): mixed
    {
        $allowed = [];
        foreach ($this->routes as [$method, $regex, $handler, $options]) {
            if (!preg_match($regex, $request->path, $m)) {
                continue;
            }
            if ($method !== $request->method) {
                $allowed[] = $method;
                continue;
            }
            $request->params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);

            if ($request->method !== 'GET') {
                Csrf::verify($request);
            }
            if ($options['auth'] ?? true) {
                $user = Auth::user() ?? throw new HttpException(401, 'Please sign in.');
                if (isset($options['role']) && !Role::from($user['role'])->atLeast($options['role'])) {
                    throw HttpException::forbidden();
                }
            }
            [$class, $action] = $handler;
            return (new $class())->$action($request);
        }
        if ($allowed) {
            throw new HttpException(405, 'Method not allowed.');
        }
        throw HttpException::notFound('Endpoint');
    }
}
