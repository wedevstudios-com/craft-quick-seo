/**
 * Buttons that copy the text of another element: `command="--copy"` with `commandfor`. What happened is said in the
 * status element after the button.
 */
const timers = new WeakMap();

async function copy(button, target) {
  let isDone = true;
  try {
    await navigator.clipboard.writeText(target.innerText.trim());
  } catch {
    isDone = false;
  }
  const status = button.nextElementSibling;
  clearTimeout(timers.get(button));
  status.textContent = '';
  // In the next frame, so that the same words are announced again.
  requestAnimationFrame(() => {
    status.textContent = isDone ? button.dataset.done : button.dataset.failed;
  });
  timers.set(button, setTimeout(() => {
    status.textContent = '';
  }, 3000));
}

if ('CommandEvent' in window) {
  // These events don't bubble.
  document.addEventListener('command', event => event.command === '--copy' && copy(event.source, event.target), true);
} else {
  document.addEventListener('click', event => {
    const button = event.target.closest?.('button[command="--copy"]');
    const target = button && document.getElementById(button.getAttribute('commandfor'));
    if (target) {
      copy(button, target);
    }
  });
}
