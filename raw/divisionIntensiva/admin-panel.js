const search = document.getElementById("member-search");
if (search) {
  const participants = document.querySelectorAll("[data-member-handle]");
  search.addEventListener("input", () => {
    const term = search.value.trim().toLowerCase();
    participants.forEach((participant) => {
      participant.hidden = !participant.dataset.memberHandle.toLowerCase().includes(term);
    });
  });
}

const copyInvitation = document.getElementById("copy-invitation");
if (copyInvitation && navigator.clipboard) {
  copyInvitation.hidden = false;
  copyInvitation.addEventListener("click", async () => {
    const status = document.getElementById("copy-status");
    try {
      await navigator.clipboard.writeText(document.getElementById("invitation-link").href);
      status.textContent = " Enlace copiado.";
    } catch {
      status.textContent = " Usa la opción de copiar enlace de tu navegador.";
    }
  });
}

const invitationForm = document.getElementById("open-invitation");
const invitationToken = window.location.hash.slice(1);
if (invitationForm && /^[a-f0-9]{64}$/.test(invitationToken)) {
  window.history.replaceState(null, "", window.location.pathname + window.location.search);
  invitationForm.elements.token.value = invitationToken;
  invitationForm.requestSubmit();
}
