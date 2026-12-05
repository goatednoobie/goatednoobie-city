import { HTMLPage } from '../Page/HTMLPage.js';
import { Render } from '../Render/Render.js';
import { PageCollection } from './PageCollection.js';
import { PageFlip } from '../PageFlip.js';
import { PageDensity } from '../Page/Page.js';
export class HTMLPageCollection extends PageCollection {
    element;
    pagesElement;
    constructor(app, render, element, items){
        super(app, render);
        this.element = element;
        this.pagesElement = items;
    }
    load() {
        for (const pageElement of this.pagesElement){
            const page = new HTMLPage(this.render, pageElement, pageElement.dataset['density'] === 'hard' ? PageDensity.HARD : PageDensity.SOFT);
            page.load();
            this.pages.push(page);
        }
        this.createSpread();
    }
}
