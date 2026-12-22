/** The settings for AI: the switch that pauses everything, and the check of a provider's key. */

document.addEventListener('click', async event => {
  const button = event.target.closest?.('[data-pause]');
  if (!button || button.ariaDisabled === 'true') {
    return;
  }
  const box = button.closest('[data-paused]');
  const status = box.querySelector('[role="status"]');
  button.ariaDisabled = 'true';
  status.textContent = '';
  try {
    const isPaused = button.dataset.pause === '1';
    const { data } = await Craft.sendActionRequest('POST', 'quick-seo/settings/pause', { data: { paused: isPaused ? 1 : 0 } });
    box.dataset.paused = isPaused ? '1' : '0';
    for (const part of box.querySelectorAll('[data-when]')) {
      part.hidden = part.dataset.when !== box.dataset.paused;
    }
    box.querySelector('[data-pause-text]').textContent = data.text;
    status.textContent = data.message;
    box.querySelector(`[data-when="${box.dataset.paused}"] [data-pause]`).focus();
  } catch (error) {
    status.textContent = error.response?.data?.message ?? box.dataset.failed;
  } finally {
    button.ariaDisabled = null;
  }
});

document.addEventListener('click', async event => {
  const button = event.target.closest?.('[data-check-key]');
  if (!button || button.ariaDisabled === 'true') {
    return;
  }
  const box = button.closest('[data-provider]');
  const status = box.querySelector('[role="status"]');
  const choice = box.querySelector('[data-models]');
  const settings = Object.fromEntries(['aiProvider', 'aiUrl', 'aiKey'].map(name => [name, box.querySelector(`[name="settings[${name}]"]`)?.value ?? '']));
  button.ariaDisabled = 'true';
  status.textContent = button.dataset.asking;
  try {
    const { data } = await Craft.sendActionRequest('POST', 'quick-seo/settings/models', { data: { settings } });
    const select = choice.querySelector('select');
    const known = box.querySelector('[name="settings[aiModel]"]').value;
    select.replaceChildren(select.options[0], ...data.models.map(model => new Option(model, model, false, model === known)));
    choice.hidden = data.models.length === 0;
    status.textContent = data.message;
  } catch (error) {
    choice.hidden = true;
    status.textContent = error.response?.data?.message ?? button.dataset.failed;
  } finally {
    button.ariaDisabled = null;
  }
});

document.addEventListener('change', event => {
  const box = event.target.closest?.('[data-provider]');
  if (box && event.target.closest('[data-models]') && event.target.value !== '') {
    box.querySelector('[name="settings[aiModel]"]').value = event.target.value;
  }
  if (box && event.target.name === 'settings[aiProvider]') {
    box.querySelector('[data-address]').hidden = event.target.value !== box.dataset.provider;
    box.querySelector('[data-models]').hidden = true;
    box.querySelector('[role="status"]').textContent = '';
  }
});
