<script>
	import {
		listenForMemberPush
	} from './modules/remit/memberPush';
	// #ifdef APP-PLUS
	import { acceptPaymentReturn } from './modules/remit/paymentReturn';

	function readPaymentReturn() {
		if (typeof plus !== 'undefined') acceptPaymentReturn(plus.runtime.arguments || '');
	}
	// #endif

	export default {
		onLaunch() {
			listenForMemberPush();
			// #ifdef APP-PLUS
			if (typeof plus !== 'undefined') plus.globalEvent.addEventListener('newintent', readPaymentReturn);
			// #endif
		},
		onShow() {
			// #ifdef APP-PLUS
			readPaymentReturn();
			// #endif
		},
	};
</script>

<style lang="scss">
	@use './modules/remit/remit';
</style>
