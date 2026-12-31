/** The WhatsApp mark (decorative; the text beside it names the action). */
export function WhatsappMark({ className }: { className: string }) {
  return (
    <svg aria-hidden="true" viewBox="0 0 24 24" className={className}>
      <path fill="#25D366" d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2Z" />
      <path
        fill="#fff"
        d="M9.2 7.3c.2-.4.4-.4.6-.4h.5c.2 0 .4 0 .5.4l.7 1.7c.1.2 0 .4-.1.6l-.5.6c-.1.1-.2.3 0 .5.7 1.2 1.6 2 2.8 2.6.2.1.4.1.5-.1l.7-.8c.2-.2.3-.2.5-.1l1.6.8c.2.1.4.2.4.3 0 .4-.1 1.2-.6 1.6-.5.5-1.4.8-2.3.6-1.3-.3-2.9-1.1-4.3-2.6-1.2-1.3-2-2.8-2.1-3.9-.1-.8.2-1.5.6-1.8Z"
      />
    </svg>
  );
}
