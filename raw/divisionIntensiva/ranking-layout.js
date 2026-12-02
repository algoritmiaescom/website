const table = document.getElementById("ranking-table");
if (table) {
  const [position, handle] = table.tHead.rows[0].cells;
  const updateOffsets = () => {
    const positionWidth = position.getBoundingClientRect().width;
    const handleWidth = handle.getBoundingClientRect().width;
    table.style.setProperty("--sticky-left-2", `${positionWidth}px`);
    table.style.setProperty("--sticky-left-3", `${positionWidth + handleWidth}px`);
  };
  updateOffsets();
  if (typeof ResizeObserver === "undefined") {
    window.addEventListener("resize", updateOffsets);
  } else {
    const observer = new ResizeObserver(updateOffsets);
    observer.observe(position);
    observer.observe(handle);
  }
}
