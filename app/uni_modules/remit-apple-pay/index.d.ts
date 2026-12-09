export function canPay(): boolean;
export function authorize(amount: string, callback: (token: string, status: string) => void): void;
export function complete(paid: boolean): void;
