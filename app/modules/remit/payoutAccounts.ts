import request from '@/request/http';

export interface PayoutAccount {
  reference: string;
  label: string;
}

export function listPayoutAccounts(method: 'bank' | 'wechat'): Promise<PayoutAccount[]> {
  return request.get<PayoutAccount[]>('app/remittance/payout-accounts', { payout_method: method }, { handleUnauthorized: false });
}
