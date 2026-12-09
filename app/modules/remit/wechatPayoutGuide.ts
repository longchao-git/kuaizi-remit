const searchInstructions = '请打开微信，搜索「跨境汇款 微汇款」小程序，按提示开通收款。';
const link = import.meta.env.VITE_REMIT_WECHAT_PAYOUT_LINK?.trim() ?? '';
const officialLink = /^https:\/\/(wxaurl\.cn|wxmpurl\.cn)\/[a-zA-Z0-9_-]+$/.test(link) ? link : '';

function showSearchInstructions() {
  uni.showModal({
    title: '开通微信收款',
    content: searchInstructions,
    showCancel: false,
    confirmText: '知道了',
  });
}

export function showWechatPayoutGuide() {
  if (!officialLink) {
    showSearchInstructions();
    return;
  }

  uni.showModal({
    title: '开通微信收款',
    content: '请前往「跨境汇款 微汇款」小程序，按提示开通收款。',
    confirmText: '打开小程序',
    success: ({ confirm }) => {
      if (!confirm) return;
      // #ifdef APP-PLUS
      plus.runtime.openURL(officialLink, showSearchInstructions);
      // #endif
      // #ifdef H5
      window.location.assign(officialLink);
      // #endif
      // #ifndef APP-PLUS || H5
      showSearchInstructions();
      // #endif
    },
  });
}
