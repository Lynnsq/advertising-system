import {
  WALMART_DEVICES,
  WALMART_PLACEMENTS,
  type DeviceType,
  type MultiplierMatrixMap,
  type MultiplierMatrixResult,
  type PlacementMultipliers,
  type PlacementType,
  type PlatformMultipliers,
} from '@/types/phase2';

export const CURRENCY_SYMBOLS: Record<string, string> = {
  USD: '$',
  CAD: 'CA$',
  MXN: 'MX$',
  EUR: '€',
  GBP: '£',
  CNY: '¥',
};

const DECIMAL_PATTERN = /^([+-])?(?:(\d+)(?:\.(\d*))?|\.(\d+))(?:[eE]([+-]?\d+))?$/;

function pow10BigInt(exponent: number): bigint {
  if (exponent <= 0) {
    return 1n;
  }
  return 10n ** BigInt(exponent);
}

/**
 * Divide numerator by denominator and round half-up (half away from zero).
 */
export function divideBigIntHalfUp(numerator: bigint, denominator: bigint): bigint {
  if (denominator === 0n) {
    return 0n;
  }
  const negative = (numerator < 0n) !== (denominator < 0n);
  const absNum = numerator < 0n ? -numerator : numerator;
  const absDen = denominator < 0n ? -denominator : denominator;

  const quotient = absNum / absDen;
  const remainder = absNum % absDen;
  const rounded = remainder * 2n >= absDen ? quotient + 1n : quotient;

  return negative && rounded !== 0n ? -rounded : rounded;
}

/**
 * Parse a decimal string/number into an exact scaled BigInt with half-up rounding.
 */
export function parseDecimalToScaledInt(
  value: string | number | null | undefined,
  scale: number,
): bigint | null {
  if (value === null || value === undefined) {
    return null;
  }
  let raw: string;
  if (typeof value === 'number') {
    if (!Number.isFinite(value)) {
      return null;
    }
    raw = Object.is(value, -0) ? '0' : String(value);
  } else {
    raw = value.trim().replace(/,/g, '');
    if (raw === '') {
      return null;
    }
  }

  const match = raw.match(DECIMAL_PATTERN);
  if (!match) {
    return null;
  }

  const sign = match[1] === '-' ? -1n : 1n;
  const intPart = match[2] ?? '0';
  const fracPart = match[3] ?? match[4] ?? '';
  const exp = match[5] ? Number.parseInt(match[5], 10) : 0;
  if (!Number.isFinite(exp)) {
    return null;
  }

  const combinedDigits = `${intPart}${fracPart}`.replace(/^0+(?=\d)/, '') || '0';
  if (combinedDigits === '0') {
    return 0n;
  }

  const rawMagnitude = BigInt(combinedDigits);
  const decimalShift = exp - fracPart.length;
  const targetShift = decimalShift + scale;

  let scaledMagnitude: bigint;
  if (targetShift >= 0) {
    scaledMagnitude = rawMagnitude * pow10BigInt(targetShift);
  } else {
    scaledMagnitude = divideBigIntHalfUp(rawMagnitude, pow10BigInt(-targetShift));
  }

  return scaledMagnitude === 0n ? 0n : sign * scaledMagnitude;
}

function insertThousandsSeparators(intDigits: string): string {
  return intDigits.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
}

export function formatScaledInt(
  scaled: bigint,
  scale: number,
  useGrouping = true,
): string {
  const isNegative = scaled < 0n;
  const absVal = isNegative ? -scaled : scaled;
  const divisor = pow10BigInt(scale);
  const intPart = absVal / divisor;
  const fracPart = absVal % divisor;

  const intStr = useGrouping ? insertThousandsSeparators(intPart.toString()) : intPart.toString();
  const signPrefix = isNegative ? '-' : '';

  if (scale <= 0) {
    return `${signPrefix}${intStr}`;
  }
  const fracStr = fracPart.toString().padStart(scale, '0');
  return `${signPrefix}${intStr}.${fracStr}`;
}

export function toFixedDecimal(
  value: string | number | null | undefined,
  decimals = 4,
): string {
  const safeDecimals = Math.max(0, Math.min(12, Math.trunc(decimals)));
  const scaled = parseDecimalToScaledInt(value, safeDecimals);
  if (scaled === null) {
    return '--';
  }
  return formatScaledInt(scaled, safeDecimals, false);
}

export function formatDecimal(
  value: string | number | null | undefined,
  decimals = 4,
  useGrouping = true,
): string {
  const safeDecimals = Math.max(0, Math.min(12, Math.trunc(decimals)));
  const scaled = parseDecimalToScaledInt(value, safeDecimals);
  if (scaled === null) {
    return '--';
  }
  return formatScaledInt(scaled, safeDecimals, useGrouping);
}

export function formatNumber(
  value: string | number | null | undefined,
  decimals = 0,
): string {
  return formatDecimal(value, decimals, true);
}

export function formatPercent(
  value: string | number | null | undefined,
  decimals = 2,
): string {
  const formatted = formatDecimal(value, decimals, true);
  if (formatted === '--') {
    return '--';
  }
  return `${formatted}%`;
}

export function getCurrencySymbol(currency: string | null | undefined): string {
  const code = (currency || 'USD').trim().toUpperCase();
  return CURRENCY_SYMBOLS[code] ?? `${code} `;
}

export function formatCurrency(
  value: string | number | null | undefined,
  currency = 'USD',
  decimals = 2,
): string {
  const safeDecimals = Math.max(0, Math.min(12, Math.trunc(decimals)));
  const scaled = parseDecimalToScaledInt(value, safeDecimals);
  if (scaled === null) {
    return '--';
  }
  const symbol = getCurrencySymbol(currency);
  if (scaled < 0n) {
    return `-${symbol}${formatScaledInt(-scaled, safeDecimals, true)}`;
  }
  return `${symbol}${formatScaledInt(scaled, safeDecimals, true)}`;
}

/**
 * Compute Walmart Connect 5 placements x 3 devices effective bid matrix using
 * exact scaled-integer BigInt arithmetic (millionths/ten-thousandths) with zero IEEE-754 drift.
 *
 * Formula:
 *   effectiveBid(p, d) = baseBid * (1 + placementPct / 100) * (1 + devicePct / 100)
 *
 * Example: 1.50 * (1 + 50/100) * (1 + 40/100) = 1.50 * 1.50 * 1.40 = '3.1500'
 */
export function computeMultiplierMatrixClient(
  baseBid: string | number | null | undefined,
  placementMultipliers: PlacementMultipliers = {},
  platformMultipliers: PlatformMultipliers = {},
  warnThreshold: string | number = 2.5,
): MultiplierMatrixResult {
  const BID_SCALE = 4; // 10^4 (ten-thousandths, DECIMAL(12,4))
  const PCT_SCALE = 4; // 10^4 on percentage -> 10^6 on (pct / 100)
  const FACTOR_ONE_MILLIONTHS = 1_000_000n; // 10^6
  const COMBINED_DIVISOR = pow10BigInt(12); // 10^6 * 10^6 = 10^12

  const parsedBase = parseDecimalToScaledInt(baseBid, BID_SCALE);
  const baseScaled4 = parsedBase !== null && parsedBase > 0n ? parsedBase : 0n;

  const parsedWarn = parseDecimalToScaledInt(warnThreshold, BID_SCALE);
  const warnScaled4 =
    parsedWarn !== null && parsedWarn > 0n ? parsedWarn : 25000n; // default 2.5000

  const normalizePctToFactor6 = (rawPct: string | number | undefined): bigint => {
    const pctScaled4 = parseDecimalToScaledInt(rawPct ?? 0, PCT_SCALE);
    const clampedPct4 = pctScaled4 !== null && pctScaled4 > 0n ? pctScaled4 : 0n;
    return FACTOR_ONE_MILLIONTHS + clampedPct4;
  };

  const placementFactors6 = {} as Record<PlacementType, bigint>;
  for (const placement of WALMART_PLACEMENTS) {
    placementFactors6[placement] = normalizePctToFactor6(placementMultipliers[placement]);
  }

  const deviceFactors6 = {} as Record<DeviceType, bigint>;
  for (const device of WALMART_DEVICES) {
    deviceFactors6[device] = normalizePctToFactor6(platformMultipliers[device]);
  }

  let maxBidScaled4 = -1n;
  let maxPlacement: PlacementType = WALMART_PLACEMENTS[0];
  let maxDevice: DeviceType = WALMART_DEVICES[0];
  let maxFactorCombined12 = 0n;

  const matrix = {} as MultiplierMatrixMap;

  for (const placement of WALMART_PLACEMENTS) {
    const pFactor6 = placementFactors6[placement];
    const row = {} as Record<DeviceType, string>;

    for (const device of WALMART_DEVICES) {
      const dFactor6 = deviceFactors6[device];
      const factorCombined12 = pFactor6 * dFactor6;
      const cellBidScaled4 = divideBigIntHalfUp(
        baseScaled4 * factorCombined12,
        COMBINED_DIVISOR,
      );

      row[device] = formatScaledInt(cellBidScaled4, BID_SCALE, false);

      if (
        cellBidScaled4 > maxBidScaled4 ||
        (cellBidScaled4 === maxBidScaled4 && factorCombined12 > maxFactorCombined12)
      ) {
        maxBidScaled4 = cellBidScaled4;
        maxPlacement = placement;
        maxDevice = device;
        maxFactorCombined12 = factorCombined12;
      }
    }

    matrix[placement] = row;
  }

  if (maxBidScaled4 < 0n) {
    maxBidScaled4 = 0n;
  }

  let factorScaled4: bigint;
  let increasePctScaled2: bigint;

  if (baseScaled4 > 0n) {
    factorScaled4 = divideBigIntHalfUp(maxBidScaled4 * pow10BigInt(4), baseScaled4);
    increasePctScaled2 = divideBigIntHalfUp(
      (maxBidScaled4 - baseScaled4) * pow10BigInt(4),
      baseScaled4,
    );
  } else {
    factorScaled4 = divideBigIntHalfUp(maxFactorCombined12, pow10BigInt(8));
    increasePctScaled2 = divideBigIntHalfUp(
      maxFactorCombined12 - pow10BigInt(12),
      pow10BigInt(8),
    );
  }

  return {
    base_bid: formatScaledInt(baseScaled4, BID_SCALE, false),
    max_effective_bid: formatScaledInt(maxBidScaled4, BID_SCALE, false),
    increase_pct: formatScaledInt(increasePctScaled2, 2, false),
    multiplier_factor: formatScaledInt(factorScaled4, BID_SCALE, false),
    exceeds_warning: factorScaled4 >= warnScaled4,
    warn_threshold: formatScaledInt(warnScaled4, BID_SCALE, false),
    max_placement: maxPlacement,
    max_device: maxDevice,
    matrix,
  };
}
