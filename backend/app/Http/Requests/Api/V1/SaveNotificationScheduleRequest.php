<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveNotificationScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        $habit = $this->route('habit') ?? $this->route('notificationSchedule')->habit;
        abort_if($habit === null, 404);

        return $this->user()->can('update', $habit);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $presence = $this->isMethod('PATCH') ? ['sometimes', 'required'] : ['required'];

        return [
            'channel' => ['sometimes', Rule::in(['expo_push'])],
            'trigger_type' => [...$presence, Rule::in(['scheduled_reminder', 'missed_window'])],
            'send_at_local_time' => [...$presence, 'date_format:H:i'],
            'days_of_week' => ['nullable', 'array', 'list', 'min:1', 'max:7'],
            'days_of_week.*' => ['integer', 'between:1,7', 'distinct'],
            'is_enabled' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function scheduleAttributes(): array
    {
        $attributes = $this->validated();

        if (isset($attributes['days_of_week'])) {
            $attributes['days_of_week'] = array_map('intval', $attributes['days_of_week']);
            sort($attributes['days_of_week']);
        }

        return $attributes;
    }
}
