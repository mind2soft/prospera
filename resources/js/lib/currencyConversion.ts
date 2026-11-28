/** Normalize a decimal without parsing it as a binary floating-point value. */
export function normalizeConversionRate(value: string): string | null {
    const decimal = value.trim().replace(',', '.');
    return /^(?:0|[1-9][0-9]{0,17})(?:\.[0-9]{1,18})?$/.test(decimal) &&
        /[1-9]/.test(decimal)
        ? decimal
        : null;
}
