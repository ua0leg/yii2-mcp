<?php

namespace Ua0leg\Yii2Mcp\components;

use Mcp\Capability\Attribute\McpTool;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;
use Throwable;
use Yii;

/**
 * Discovers and runs #[McpTool] methods in-process (same tools as HTTP MCP, no remote round-trip).
 */
class LocalMcpRunner
{
    /** @var list<class-string> */
    private array $toolClasses;

    /** @var array<string, array{class: class-string, method: string, description: string, parameters: array}>|null */
    private ?array $registry = null;

    /**
     * @param list<class-string> $toolClasses
     */
    public function __construct(array $toolClasses = [])
    {
        $this->toolClasses = $toolClasses;
    }

    /**
     * OpenAI / DeepSeek chat.completions tools list.
     *
     * @param list<string>|null $allowedNames null = all
     * @return list<array<string, mixed>>
     */
    public function openAiTools(?array $allowedNames = null): array
    {
        $allowed = $allowedNames === null ? null : array_fill_keys($allowedNames, true);
        $out = [];
        foreach ($this->registry() as $name => $meta) {
            if ($allowed !== null && !isset($allowed[$name])) {
                continue;
            }
            $out[] = [
                'type'     => 'function',
                'function' => [
                    'name'        => $name,
                    'description' => $meta['description'],
                    'parameters'  => $meta['parameters'],
                ],
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{ok: bool, name: string, result?: mixed, error?: string}
     */
    public function call(string $name, array $arguments = []): array
    {
        $registry = $this->registry();
        if (!isset($registry[$name])) {
            return ['ok' => false, 'name' => $name, 'error' => 'Unknown tool: ' . $name];
        }

        $meta = $registry[$name];
        try {
            $class = $meta['class'];
            $instance = new $class();
            $result = $instance->{$meta['method']}(...$this->orderedArgs($class, $meta['method'], $arguments));

            return ['ok' => true, 'name' => $name, 'result' => $result];
        } catch (Throwable $e) {
            Yii::error($e, __METHOD__);

            return ['ok' => false, 'name' => $name, 'error' => $e->getMessage()];
        }
    }

    /**
     * @return array<string, array{class: class-string, method: string, description: string, parameters: array}>
     */
    private function registry(): array
    {
        if ($this->registry !== null) {
            return $this->registry;
        }

        $this->registry = [];
        foreach ($this->toolClasses as $class) {
            $ref = new ReflectionClass($class);
            foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->isConstructor() || $method->isStatic() || $method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                $attrs = $method->getAttributes(McpTool::class);
                if ($attrs === []) {
                    continue;
                }
                /** @var McpTool $attr */
                $attr = $attrs[0]->newInstance();
                $name = $attr->name ?: $method->getName();
                $this->registry[$name] = [
                    'class'       => $class,
                    'method'      => $method->getName(),
                    'description' => (string) ($attr->description ?: $name),
                    'parameters'  => $this->parametersSchema($method),
                ];
            }
        }

        return $this->registry;
    }

    /**
     * @return array{type: string, properties: array<string, mixed>|\stdClass, required: list<string>}
     */
    private function parametersSchema(ReflectionMethod $method): array
    {
        $properties = [];
        $required = [];
        foreach ($method->getParameters() as $param) {
            $schema = $this->typeSchema($param->getType());
            if ($param->isDefaultValueAvailable()) {
                $default = $param->getDefaultValue();
                if ($default !== null) {
                    $schema['default'] = $default;
                }
            }
            $properties[$param->getName()] = $schema;
            if (!$param->isOptional() && !$param->allowsNull()) {
                $required[] = $param->getName();
            }
        }

        // Empty PHP [] encodes as JSON [] — some LLM APIs require properties to be an object {}.
        return [
            'type'       => 'object',
            'properties' => $properties === [] ? new \stdClass() : $properties,
            'required'   => $required,
        ];
    }

    private function typeSchema(mixed $type): array
    {
        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $t) {
                if ($t instanceof ReflectionNamedType && $t->getName() !== 'null') {
                    return $this->namedTypeSchema($t);
                }
            }

            return ['type' => 'string'];
        }
        if ($type instanceof ReflectionNamedType) {
            return $this->namedTypeSchema($type);
        }

        return ['type' => 'string'];
    }

    private function namedTypeSchema(ReflectionNamedType $type): array
    {
        $name = $type->getName();
        $schema = match ($name) {
            'int'   => ['type' => 'integer'],
            'float' => ['type' => 'number'],
            'bool'  => ['type' => 'boolean'],
            'array' => ['type' => 'array'],
            default => ['type' => 'string'],
        };
        if ($type->allowsNull()) {
            $schema['type'] = [$schema['type'], 'null'];
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $arguments
     * @return list<mixed>
     */
    private function orderedArgs(string $class, string $method, array $arguments): array
    {
        $ref = new ReflectionMethod($class, $method);
        $ordered = [];
        foreach ($ref->getParameters() as $param) {
            $key = $param->getName();
            if (array_key_exists($key, $arguments)) {
                $ordered[] = $this->castArg($param->getType(), $arguments[$key]);
                continue;
            }
            if ($param->isDefaultValueAvailable()) {
                $ordered[] = $param->getDefaultValue();
                continue;
            }
            if ($param->allowsNull()) {
                $ordered[] = null;
                continue;
            }
            throw new \InvalidArgumentException("Missing argument: {$key}");
        }

        return $ordered;
    }

    private function castArg(mixed $type, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        $named = null;
        if ($type instanceof ReflectionNamedType) {
            $named = $type->getName();
        } elseif ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $t) {
                if ($t instanceof ReflectionNamedType && $t->getName() !== 'null') {
                    $named = $t->getName();
                    break;
                }
            }
        }

        return match ($named) {
            'int'   => (int) $value,
            'float' => (float) str_replace(',', '.', preg_replace('/[^\d.,\-]/u', '', (string) $value) ?: '0'),
            'bool'  => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $value,
            'array' => is_array($value) ? $value : json_decode((string) $value, true),
            default => $value,
        };
    }
}
