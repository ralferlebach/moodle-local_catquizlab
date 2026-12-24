// Fixture (#190 DoD01), never part of the plugin: response HTML written into the DOM.
// Expected: js-dom-html-from-value
export const show = (node, response) => {
    node.innerHTML = response.html;
};
