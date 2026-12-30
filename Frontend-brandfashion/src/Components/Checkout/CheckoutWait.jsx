'use client'
import './CheckoutWait.css'

// THE CHECKOUT BEFORE ITS CART IS HERE (29 Dec 2026). A TWIN. `loading`: the form's title in the form's place over grey
// blocks as tall as the form, so nothing moves when it arrives. `placed`: the same without the sentence, while the
// confirmation page opens. `failed`: the cart could not be read; the button reads it again.
export default function CheckoutWait({ view, onRetry, isRTL, children }) {
  const t = (en, ar) => (isRTL ? ar : en)
  const failed = view === 'failed'

  return (
    <div className="wz-checkout wz-cowait" dir={isRTL ? 'rtl' : 'ltr'}>
      {failed ? (
        <div key="failed" className="wz-checkout-inner wz-cowait__failed" role="alert">
          <h1 className="wz-checkout-title">{t("We couldn't load your cart", 'تعذّر تحميل سلتك')}</h1>
          <button type="button" className="wz-checkout-place wz-cowait__again" onClick={onRetry}>
            {t('Try again', 'حاول مرة أخرى')}
          </button>
        </div>
      ) : (
        <div key="loading" className="wz-checkout-inner" aria-busy="true">
          <h1 className="wz-checkout-title">{t('Checkout', 'إتمام الطلب')}</h1>
          <p className="wz-checkout-sub" role="status">
            {view === 'placed' ? '\u00a0' : t('Loading your cart…', 'جارٍ تحميل سلتك…')}
          </p>
          {children}
          <div className="wz-checkout-grid" aria-hidden="true">
            <div>
              <div className="wz-cowait__block" />
              <div className="wz-cowait__block is-tall" />
              <div className="wz-cowait__block" />
            </div>
            <div className="wz-cowait__block is-tall" />
          </div>
        </div>
      )}
    </div>
  )
}
