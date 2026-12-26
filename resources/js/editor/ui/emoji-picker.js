/**
 * Emoji/highlight popovers.
 *
 * Phase 1 mechanical split from resources/js/editor.js (behavior-preserving).
 */
import { Highlight } from '@tiptap/extension-highlight';

import { openColorPicker, toolbarButton } from '../ui/color-picker.js';

let closeOpenPicker = null;

const EMOJI_PRESETS = [
  '😊','😂','❤️','👍','🎉','🔥','⭐','☀️','🔗','📌',
  '💡','⚡','🎯','💪','👏','😎','🤔','🙏','💕','🔄',
  '🎨','📝','🚀','👋','🎈','✨','💯','🏆','✅','🎁',
  '👀','💡','📢','🎵','👑','🌟','💥','🆕','📊','📈',
  '🔒','🔓','💰','📅','📍','🎓','🏠','🌍','📚','📖',
];

// ── Highlight picker helper (for toolbar button) ────────────────────────────
function __openHighlightPicker(editor) {
  const btn = toolbarButton(editor, '.vl-hl-btn');
  if (!btn) return;
  const color = editor.getAttributes('highlight').color || '#ffff00';
  openColorPicker({
    anchor: btn,
    currentColor: color,
    onSelect(hex) {
      editor.chain().focus().toggleHighlight({ color: hex }).run();
    },
    onRemove() {
      editor.chain().focus().unsetHighlight().run();
    },
  });
}

// ── Emoji picker popover ─────────────────────────────────────────────────────
function openEmojiPicker(editor) {
  // Looked up by class: the title is translated and moves to a data attribute
  // while the tooltip is shown.
  const btn = toolbarButton(editor, '.vl-emoji-toolbar-btn');
  if (!btn) return;
  closeOpenPicker?.();

  const popover = document.createElement('div');
  popover.className = 'vl-emoji-picker';

  const grid = document.createElement('div');
  grid.className = 'vl-emoji-grid';

  EMOJI_PRESETS.forEach(emoji => {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'vl-emoji-btn';
    btn.textContent = emoji;
    btn.addEventListener('mousedown', e => {
      e.preventDefault();
      editor.chain().focus().insertContent(emoji).run();
      close();
    });
    grid.appendChild(btn);
  });

  popover.appendChild(grid);
  document.body.appendChild(popover);

  const ar = btn.getBoundingClientRect();
  popover.style.left = Math.max(4, ar.left - 4) + 'px';
  popover.style.top = (ar.bottom + 4) + 'px';

  function close() {
    popover.remove();
    document.removeEventListener('mousedown', onOutsideMousedown, true);
    if (closeOpenPicker === close) closeOpenPicker = null;
  }
  function onOutsideMousedown(e) {
    if (!popover.contains(e.target) && e.target !== btn) close();
  }
  closeOpenPicker = close;
  setTimeout(() => {
    if (popover.isConnected) document.addEventListener('mousedown', onOutsideMousedown, true);
  }, 0);
}

// Shared drag-handle grip for draggable divider blocks

export { EMOJI_PRESETS, __openHighlightPicker, openEmojiPicker };
