<?php

declare(strict_types=1);

namespace App\Filament\Resources\Appointments\Widgets;

use App\Models\Appointment;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Saade\FilamentFullCalendar\Data\EventDropInfo;
use Saade\FilamentFullCalendar\Data\EventInfo;
use Saade\FilamentFullCalendar\Data\EventResizeInfo;
use Saade\FilamentFullCalendar\Data\FetchInfo;
use Saade\FilamentFullCalendar\Widgets\FullCalendarWidget;

class CalendarWidget extends FullCalendarWidget
{
    public Model | string | null $model = Appointment::class;

    protected string $modalWidth = 'xl';

    public function config(): array
    {
        return [
            'firstDay' => 1,
            'headerToolbar' => [
                'left' => 'prev,next today',
                'center' => 'title',
                'right' => 'dayGridMonth,timeGridWeek',
            ],
            'eventTimeFormat' => [
                'hour' => '2-digit',
                'minute' => '2-digit',
                'omitZeroMinute' => false,
            ],
            'aspectRatio' => 1.35,
            'dayMaxEvents' => true,
            'allDaySlot' => false,
            'eventClass' => 'calendar-event',
            'eventInnerClass' => 'calendar-event-inner',
            'columnMoreLinkClass' => 'calendar-more-link',
            'highlightClass' => 'calendar-highlight',
        ];
    }

    public function jsCallbacks(): array
    {
        $todayClass = <<<'JS'
            (info) => info.isToday ? 'calendar-today' : ''
        JS;

        return [
            'dayCellClass' => $todayClass,
            'dayLaneClass' => $todayClass,
        ];
    }

    public function fetchEvents(FetchInfo $fetchInfo): array
    {
        $from = Carbon::parse($fetchInfo->start)->startOfDay()->toDateString();
        $until = Carbon::parse($fetchInfo->end)->endOfDay()->toDateString();

        return Appointment::query()
            ->with('beneficiary:id,full_name')
            ->betweenDates($from, $until)
            ->get()
            ->map->toEventData()
            ->toArray();
    }

    protected function onEventDrop(EventDropInfo $info): bool
    {
        return $this->update($info->event);
    }

    protected function onEventResize(EventResizeInfo $info): bool
    {
        return $this->update($info->event);
    }

    private function update(EventInfo $event): bool
    {
        $this->resolveEventRecord($event->id)
            ->updateDateTime($event->start, $event->end);

        return false;
    }

    public function eventContent(): string
    {
        return <<<'JS'
            function({ event, timeText }) {
                const html = `
                    <div class="calendar-event-content">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-bold">${timeText}</span>
                        </div>

                        <div class="overflow-hidden text-ellipsis whitespace-nowrap">
                            ${event.extendedProps.description}
                        </div>
                    </div>
                `;

                return { html };
            }
        JS;
    }
}
