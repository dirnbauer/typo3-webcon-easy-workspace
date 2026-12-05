import Modal from '@typo3/backend/modal.js';
import { SeverityEnum } from '@typo3/backend/enum/severity.js';
import { label } from '@webconsulting/webcon-easy-workspace/menu-context.js';
import { keepOpenAcrossModal, focusedControl } from '@webconsulting/webcon-easy-workspace/menu-dropdown.js';

/** Records a set of cleanup lines stands for: each copy and the translations folded into it. */
export function copyRecordTotal(copies) {
  return (Array.isArray(copies) ? copies : []).reduce((sum, copy) => sum + (copy?.members?.length || copy?.records?.length || 0), 0);
}

/**
 * Ask before discarding drafts without changes, in every layout: a discard
 * cannot be undone, even one that changes nothing on the website. Core's
 * confirm modal, info severity, the number of records named. Resolves
 * false when the editor cancels or closes the modal. The modal hides the
 * dropdown; it opens again when the modal is gone.
 */
export function confirmDiscardCopies(host, group, copies) {
  const count = copyRecordTotal(copies);
  return new Promise((resolve) => {
    let settled = false;
    const settle = (value) => {
      if (settled) return;
      settled = true;
      resolve(value);
    };
    const modal = Modal.confirm(
      label(host, 'toolbar.cleanup.confirm.title'),
      label(host, 'toolbar.cleanup.confirm.message', { count }),
      SeverityEnum.info,
      [
        { text: label(host, 'discard.modal.cancel'), btnClass: 'btn-default', name: 'cancel', trigger: () => { settle(false); modal?.hideModal?.(); } },
        { text: label(host, 'toolbar.cleanup.confirm.button'), btnClass: 'btn-info', name: 'discard', active: true, trigger: () => { settle(true); modal?.hideModal?.(); } },
      ],
    );
    modal?.addEventListener?.('typo3-modal-hidden', () => settle(false));
    keepOpenAcrossModal(host, modal, focusedControl(host));
  });
}
