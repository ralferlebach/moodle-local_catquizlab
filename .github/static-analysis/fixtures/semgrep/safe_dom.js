// Fixture (#190 DoD01): text through textContent, a literal cleared with innerHTML.
// Expected: no finding
export const show = (node, response) => {
    node.innerHTML = '';
    node.textContent = response.text;
};
