/** Buttons that send a test alert. What happened is said in the status element after the button. */
document.addEventListener('click', async event => {
  const button = event.target.closest?.('[data-test-alert]');
  if (!button || button.ariaDisabled === 'true') {
    return;
  }
  const status = button.nextElementSibling;
  button.ariaDisabled = 'true';
  status.textContent = '';
  try {
    const { data } = await Craft.sendActionRequest('POST', 'quick-seo/settings/test-alert', { data: { channel: button.dataset.testAlert } });
    status.textContent = data.message;
  } catch (error) {
    status.textContent = error.response?.data?.message ?? button.dataset.failed;
  } finally {
    button.ariaDisabled = null;
  }
});
