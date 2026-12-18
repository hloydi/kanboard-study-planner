<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StudyPlanner\Service;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class Week
{
    public readonly int $start;
    public readonly int $end;
    private readonly DateTimeImmutable $monday;

    public function __construct(public readonly string $date, public readonly DateTimeZone $timezone)
    {
        $monday = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $timezone);
        if (!$monday || $monday->format('Y-m-d') !== $date || $monday->format('N') !== '1') {
            throw new InvalidArgumentException('Выберите дату понедельника в календаре.');
        }
        $this->monday = $monday;
        $this->start = $monday->getTimestamp();
        $this->end = $monday->modify('+7 days')->setTime(0, 0)->getTimestamp();
    }

    public static function current(DateTimeZone $timezone): self
    {
        $monday = new DateTimeImmutable('monday this week', $timezone);
        return new self($monday->format('Y-m-d'), $timezone);
    }

    public function day(int $number): string
    {
        return $this->monday->modify('+'.($number - 1).' days')->format('Y-m-d');
    }

    public function parseStart(mixed $value): int
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $value)) {
            throw new InvalidArgumentException('Укажите дату и время начала.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $this->timezone);
        if (!$date || $date->format('Y-m-d\TH:i') !== $value) {
            throw new InvalidArgumentException('Указанное время отсутствует в календаре этого часового пояса.');
        }
        return $date->getTimestamp();
    }

    public function format(int $timestamp, string $format): string
    {
        return (new DateTimeImmutable('@'.$timestamp))->setTimezone($this->timezone)->format($format);
    }

    public function parseAvailability(array $days): array
    {
        $ranges = [];
        for ($day = 1; $day <= 7; $day++) {
            $value = $days[$day] ?? '';
            if (!is_string($value)) {
                throw new InvalidArgumentException('Время каждого дня указывается одной строкой.');
            }
            if (trim($value) === '') {
                continue;
            }
            $dailyRanges = [];
            foreach (explode(',', $value) as $range) {
                if (!preg_match('/^(\d{2}:\d{2})\s*[-–—]\s*(\d{2}:\d{2})$/uD', trim($range), $parts)) {
                    throw new InvalidArgumentException("{$this->day($day)}. Укажите интервалы в формате 09:00–12:30, 14:00–17:00.");
                }
                $dailyRanges[] = ['day' => $day, 'start' => $parts[1], 'end' => $parts[2]];
            }
            usort($dailyRanges, static fn ($left, $right) => $left['start'] <=> $right['start']);
            $previousEnd = null;
            foreach ($dailyRanges as $range) {
                [$start, $end] = $this->interval($range);
                if ($previousEnd !== null && $start < $previousEnd) {
                    throw new InvalidArgumentException("{$this->day($day)}. Интервалы пересекаются.");
                }
                $previousEnd = $end;
                $ranges[] = $range;
            }
        }
        return $ranges;
    }

    public function interval(array $range): array
    {
        $date = $this->day($range['day']);
        $start = $this->parseStart($date.'T'.$range['start']);
        $end = $range['end'] === '24:00'
            ? $this->parseStart($this->day($range['day'] + 1).'T00:00')
            : $this->parseStart($date.'T'.$range['end']);
        if ($end <= $start) {
            throw new InvalidArgumentException("$date. Окончание интервала должно быть позже начала.");
        }
        return [$start, $end];
    }
}
