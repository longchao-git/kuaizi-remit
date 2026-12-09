import request from '@/request/http';

export interface PayoutAccount {
  reference: string;
  label: string;
  relationship?: RecipientRelationship | '01';
  revision?: string;
}

export const recipientRelationships = { '02': '配偶', '03': '子女', '04': '父母', '12': '朋友' } as const;
export type RecipientRelationship = keyof typeof recipientRelationships;
export type RecipientInput = { name: string; relationship: RecipientRelationship; payout_method: 'bank' | 'wechat'; account_hint: string };
export type SimulatedRecipient = RecipientInput & PayoutAccount & { revision: string };

export function listPayoutAccounts(method: 'bank' | 'wechat'): Promise<PayoutAccount[]> {
  return request.get<PayoutAccount[]>('app/remittance/payout-accounts', { payout_method: method }, { handleUnauthorized: false });
}

const recipientsPath = 'app/remittance/simulated-recipients';
const draftsPath = 'app/remittance/payout-account-drafts';

export const bankRecipientRelationships = { '01': '本人', ...recipientRelationships } as const;
export type BankRecipientRelationship = keyof typeof bankRecipientRelationships;
export type BankCardInput = { first_name: string; last_name: string; account: string; phone: string };
export type BankRecipient = BankCardInput & { relationship: BankRecipientRelationship };
export type SavedBankCard = Pick<BankRecipient, 'first_name' | 'last_name' | 'relationship'> & {
  reference: string;
  revision: string;
  masked_account: string;
};
export type SavedBankCardPage = { list: SavedBankCard[]; page: number; total_pages: number };

export function listSavedBankCards(page = 1): Promise<SavedBankCardPage> {
  return request.get<SavedBankCardPage>(draftsPath, { saved_bank: 1, page }, { handleUnauthorized: false });
}

export function listSimulatedRecipients(): Promise<SimulatedRecipient[]> {
  return request.get<SimulatedRecipient[]>(recipientsPath, {}, { handleUnauthorized: false });
}

export function saveSimulatedRecipient(reference: string, input: RecipientInput & { revision?: string }): Promise<SimulatedRecipient> {
  return request.put<SimulatedRecipient>(`${recipientsPath}/${reference}`, input, { handleUnauthorized: false });
}
