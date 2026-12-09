import { shallowRef } from 'vue';

const returnUrl = /^kuaiziremit:\/\/payment\/return\?order=([a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})&attempt=([a-f0-9]{32})$/;
export const pendingPaymentReturn = shallowRef<{ reference: string; attempt: string }>();
let lastArguments: string | undefined;

export function acceptPaymentReturn(args: string) {
  if (args === lastArguments) return;
  const match = returnUrl.exec(args);
  if (!match) return;
  lastArguments = args;
  pendingPaymentReturn.value = { reference: match[1], attempt: match[2] };
}
