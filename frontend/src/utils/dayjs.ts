import dayjs from 'dayjs';
import utc from 'dayjs/plugin/utc';
import timezone from 'dayjs/plugin/timezone';
import 'dayjs/locale/zh-cn';
import 'dayjs/locale/en';

dayjs.extend(utc);
dayjs.extend(timezone);

export type TimezoneId =
  | 'UTC'
  | 'America/Los_Angeles'
  | 'America/New_York'
  | 'Asia/Shanghai';

export interface TimezoneOption {
  value: TimezoneId;
  code: string;
  labelZh: string;
  labelEn: string;
}

export const TIMEZONE_OPTIONS: readonly TimezoneOption[] = [
  {
    value: 'America/Los_Angeles',
    code: 'PST/PDT',
    labelZh: 'America/Los_Angeles (美西)',
    labelEn: 'America/Los_Angeles (US West)',
  },
  {
    value: 'America/New_York',
    code: 'EST/EDT',
    labelZh: 'America/New_York (美东)',
    labelEn: 'America/New_York (US East)',
  },
  {
    value: 'UTC',
    code: 'UTC',
    labelZh: 'UTC (协调世界时)',
    labelEn: 'UTC (Coordinated Universal Time)',
  },
  {
    value: 'Asia/Shanghai',
    code: 'CST',
    labelZh: 'Asia/Shanghai (北京时间)',
    labelEn: 'Asia/Shanghai (Beijing)',
  },
] as const;

export function isValidTimezone(value: string | null | undefined): value is TimezoneId {
  return TIMEZONE_OPTIONS.some((item) => item.value === value);
}

export function formatDateTime(
  isoUtc: string | number | Date | null | undefined,
  tz: string,
  fmt = 'YYYY-MM-DD HH:mm:ss',
): string {
  if (isoUtc === null || isoUtc === undefined || isoUtc === '') {
    return '--';
  }
  const parsed = dayjs.utc(isoUtc);
  if (!parsed.isValid()) {
    return '--';
  }
  const targetTz = isValidTimezone(tz) ? tz : 'America/Los_Angeles';
  return parsed.tz(targetTz).format(fmt);
}

export { dayjs };
export default dayjs;
