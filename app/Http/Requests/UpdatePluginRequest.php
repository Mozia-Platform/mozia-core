<?php

namespace App\Http\Requests;

use App\Support\Plugins\BasePlugin;
use App\Support\Plugins\PluginManager;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdatePluginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'config' => ['sometimes', 'array'],
            'enabled' => ['sometimes', 'boolean'],
            'remove_secret_fields' => ['sometimes', 'array'],
            'remove_secret_fields.*' => ['string', 'max:128'],
            ...$this->pluginConfigRules(),
        ];
    }

    /**
     * The plugin's own rules for the settings it enforces (BasePlugin::configRules()),
     * under `config.`.
     *
     * @return array<string, array<int, mixed>>
     */
    protected function pluginConfigRules(): array
    {
        $pluginId = $this->route('pluginId');
        $plugin = is_string($pluginId) ? app(PluginManager::class)->get($pluginId) : null;

        if (! $plugin instanceof BasePlugin) {
            return [];
        }

        $rules = [];

        foreach ($plugin->configRules() as $field => $fieldRules) {
            $rules["config.{$field}"] = $fieldRules;
        }

        return $rules;
    }
}
