import Foundation
import PassKit

final class RemitApplePayIOS: NSObject, PKPaymentAuthorizationControllerDelegate {
    private static let shared = RemitApplePayIOS()
    private static let supportedNetworks: [PKPaymentNetwork] = [.visa, .masterCard]
    private var controller: PKPaymentAuthorizationController?
    private var callback: ((String, String) -> Void)?
    private var completion: ((PKPaymentAuthorizationResult) -> Void)?
    private var authorizationTimeout: DispatchWorkItem?

    static func canPay() -> Bool {
        PKPaymentAuthorizationController.canMakePayments(usingNetworks: supportedNetworks)
    }

    static func authorize(_ amount: String, _ callback: @escaping (String, String) -> Void) {
        DispatchQueue.main.async {
            shared.present(amount: amount, callback: callback)
        }
    }

    static func complete(_ paid: Bool) {
        DispatchQueue.main.async {
            shared.finish(status: paid ? .success : .failure)
        }
    }

    private func present(amount: String, callback: @escaping (String, String) -> Void) {
        guard controller == nil else {
            callback("", "busy")
            return
        }

        let total = NSDecimalNumber(string: amount, locale: Locale(identifier: "en_US_POSIX"))
        guard total != NSDecimalNumber.notANumber, total.compare(NSDecimalNumber.zero) == .orderedDescending,
              Self.canPay() else {
            callback("", "unavailable")
            return
        }

        let request = PKPaymentRequest()
        request.merchantIdentifier = "merchant.com.kuaizi.remit"
        request.countryCode = "ES"
        request.currencyCode = "EUR"
        request.supportedNetworks = Self.supportedNetworks
        request.merchantCapabilities = .capability3DS
        request.paymentSummaryItems = [PKPaymentSummaryItem(label: "筷子闪汇", amount: total)]

        let controller = PKPaymentAuthorizationController(paymentRequest: request)
        self.callback = callback
        self.controller = controller
        controller.delegate = self
        controller.present { presented in
            if !presented {
                self.controller = nil
                self.deliver(token: "", status: "unavailable")
            }
        }
    }

    func paymentAuthorizationController(
        _ controller: PKPaymentAuthorizationController,
        didAuthorizePayment payment: PKPayment,
        handler: @escaping (PKPaymentAuthorizationResult) -> Void
    ) {
        let token = payment.token.paymentData.base64EncodedString()
        guard !token.isEmpty, callback != nil else {
            handler(PKPaymentAuthorizationResult(status: .failure, errors: nil))
            return
        }

        completion = handler
        let timeout = DispatchWorkItem { [weak self] in self?.finish(status: .failure) }
        authorizationTimeout = timeout
        DispatchQueue.main.asyncAfter(deadline: .now() + 25, execute: timeout)
        deliver(token: token, status: "authorized")
    }

    func paymentAuthorizationControllerDidFinish(_ controller: PKPaymentAuthorizationController) {
        finish(status: .failure)
        controller.dismiss {
            self.controller = nil
            self.deliver(token: "", status: "cancelled")
        }
    }

    private func deliver(token: String, status: String) {
        let callback = self.callback
        self.callback = nil
        callback?(token, status)
    }

    private func finish(status: PKPaymentAuthorizationStatus) {
        authorizationTimeout?.cancel()
        authorizationTimeout = nil
        let handler = completion
        completion = nil
        handler?(PKPaymentAuthorizationResult(status: status, errors: nil))
    }
}
