<?php

declare(strict_types=1);

namespace App\Llm;

use App\Tools\Tool;
use stdClass;

/**
 * A tool offered to the LLM: name, description and JSON Schema of its input. Empty objects are
 * kept as stdClass so they encode as {} (an empty schema or an empty "properties" becomes {}).
 */
final readonly class LlmToolDefinition
{
    /** @var array<string, mixed>|stdClass */
    public array|stdClass $inputSchema;

    /**
     * @param array<string, mixed>|stdClass $inputSchema
     */
    public function __construct(
        public string $name,
        public string $description,
        array|stdClass $inputSchema,
    ) {
        if (is_array($inputSchema)) {
            if ($inputSchema === []) {
                $inputSchema = new stdClass();
            } elseif (array_key_exists('properties', $inputSchema) && $inputSchema['properties'] === []) {
                $inputSchema['properties'] = new stdClass();
            }
        }
        $this->inputSchema = $inputSchema;
    }

    public static function fromTool(Tool $tool): self
    {
        return new self($tool->name, $tool->description, $tool->inputSchema);
    }

    /**
     * @return array{name: string, description: string, input_schema: array<string, mixed>|stdClass}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'description' => $this->description, 'input_schema' => $this->inputSchema];
    }
}
