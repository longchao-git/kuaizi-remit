const minimumMinor = 10;
const maximumMinor = 99_999_999_900;

export const remittanceAmountError = `请输入有效金额，最低 €${(minimumMinor / 100).toFixed(2)}，最多两位小数。`;

export function parseRemittanceAmountMinor(amount: string): number {
  const match = /^(\d{1,9})(?:\.(\d{0,2}))?$/.exec(amount);
  return match ? Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0')) : 0;
}

export function isRemittanceAmountAllowed(minor: number): boolean {
  return minor >= minimumMinor && minor <= maximumMinor;
}
