(async () => {
  const check = (condition, message) => {
    if (!condition) throw new Error(message);
    document.body.dataset.paymentSearchChecks = String(Number(document.body.dataset.paymentSearchChecks || 0) + 1);
  };
  const pause = () => new Promise(resolve => setTimeout(resolve, 120));
  try {
    if (document.readyState === 'loading') await new Promise(resolve => document.addEventListener('DOMContentLoaded', resolve, { once: true }));
    await pause();
    const field = jQuery('#membershippayments-user_id');
    check(Boolean(field.data('select2')), 'search widget initialised');
    check(field.val() === '2', 'previous selection retained');
    field.select2('open');
    const search = document.querySelector('.select2-search__field');
    check(Boolean(search), 'text search always available');
    const filter = async value => {
      jQuery(search).val(value).trigger('input');
      await pause();
      return Array.from(document.querySelectorAll('.select2-results__option[aria-selected]'));
    };
    let options = await filter('ROSS');
    check(options.length === 1 && options[0].textContent.includes('Rossi Ada'), 'surname search is case insensitive');
    options = await filter('ada@');
    check(options.length === 1 && options[0].textContent.includes('ada@example.invalid'), 'email substring search works');
    jQuery(search).trigger(jQuery.Event('keydown', { which: 13, keyCode: 13, key: 'Enter' }));
    await pause();
    check(field.val() === '1', 'keyboard selects the matching member ID');
    check(new FormData(document.querySelector('#payment-form')).get('MembershipPayments[user_id]') === '1', 'submitted member ID remains unchanged');
    field.select2('open');
    const nextSearch = document.querySelector('.select2-search__field');
    jQuery(nextSearch).val('xss@').trigger('input');
    await pause();
    check(!document.querySelector('.select2-results img') && window.fixtureXss !== true, 'search results do not execute member-label HTML');
    const box = document.querySelector('.select2-container').getBoundingClientRect();
    document.body.dataset.paymentSearchViewport = String(window.innerWidth);
    check(box.width > 0 && box.right <= window.innerWidth + 1, 'selector fits the current viewport');
    document.body.dataset.paymentSearchResult = 'pass';
  } catch (error) {
    document.body.dataset.paymentSearchResult = 'fail';
    document.body.dataset.paymentSearchError = error.message;
  }
})();
