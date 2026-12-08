<?php

namespace NomiraX\Whmcs;

use WHMCS\Database\Capsule;

/** The addon's settings (Setup > Addon Modules > NomiraX > Configure). */
final class Settings
{
    /** @var array<string,string> */
    private $values;

    private function __construct(array $values)
    {
        $this->values = $values;
    }

    public static function load(): self
    {
        $rows = Capsule::table('tbladdonmodules')->where('module', 'nomirax')->pluck('value', 'setting');
        $values = [];
        foreach ($rows as $k => $v) {
            $values[$k] = (string) $v;
        }
        return new self($values);
    }

    public function nomiraxUrl(): string
    {
        return rtrim(trim($this->values['nomirax_url'] ?? ''), '/');
    }

    /** The API key in plain text. WHMCS stores "password" fields encrypted; decrypt when it is. */
    public function apiKey(): string
    {
        $raw = trim($this->values['api_key'] ?? '');
        if ($raw === '') {
            return '';
        }
        if (strpos($raw, 'nxp_') === 0) {
            return $raw;
        }
        if (function_exists('decrypt')) {
            $plain = trim((string) decrypt($raw));
            if (strpos($plain, 'nxp_') === 0) {
                return $plain;
            }
        }
        return $raw;
    }

    /** @return int[] department ids to send; empty = all */
    public function departments(): array
    {
        $ids = array_filter(array_map('intval', explode(',', $this->values['departments'] ?? '')));
        return array_values($ids);
    }

    public function isConfigured(): bool
    {
        return $this->nomiraxUrl() !== '' && strpos($this->apiKey(), 'nxp_') === 0;
    }

    public function sendsDepartment(int $deptId): bool
    {
        $only = $this->departments();
        return count($only) === 0 || in_array($deptId, $only, true);
    }
}
