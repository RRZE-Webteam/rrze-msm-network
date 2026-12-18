<?php
/**
 * Minimal doubles of the WordPress REST classes for the standalone tests
 * (only what Rest\RestRoutes uses).
 */
declare(strict_types=1);

if (!class_exists('WP_Error')) {
    class WP_Error {
        private string $code;
        private string $message;
        private mixed $data;

        public function __construct(string $code = '', string $message = '', mixed $data = '') {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
        }

        public function get_error_code(): string {
            return $this->code;
        }

        public function get_error_message(): string {
            return $this->message;
        }

        public function get_error_data(): mixed {
            return $this->data;
        }
    }
}

if (!class_exists('WP_REST_Request')) {
    class WP_REST_Request {
        private string $method;
        private string $route;
        private array $headers;
        private string $body;
        private array $params;

        public function __construct(string $method, string $route, array $headers, string $body, array $params = []) {
            $this->method = $method;
            $this->route = $route;
            $this->body = $body;
            $this->params = $params;
            $this->headers = [];

            foreach ($headers as $name => $value) {
                // WordPress keeps headers lower case with "_" and as lists.
                $this->headers[str_replace('-', '_', strtolower((string)$name))] = [(string)$value];
            }
        }

        public function get_method(): string {
            return $this->method;
        }

        public function get_route(): string {
            return $this->route;
        }

        public function get_headers(): array {
            return $this->headers;
        }

        public function get_body(): string {
            return $this->body;
        }

        public function get_param(string $name): mixed {
            return $this->params[$name] ?? null;
        }
    }
}

if (!class_exists('WP_REST_Response')) {
    class WP_REST_Response {
        private mixed $data;
        private int $status;
        private array $headers = [];

        public function __construct(mixed $data = null, int $status = 200) {
            $this->data = $data;
            $this->status = $status;
        }

        public function header(string $name, string $value): void {
            $this->headers[$name] = $value;
        }

        public function get_data(): mixed {
            return $this->data;
        }

        public function get_status(): int {
            return $this->status;
        }

        public function get_headers(): array {
            return $this->headers;
        }
    }
}
