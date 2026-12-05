import { ImagePage } from '../Page/ImagePage.js';
import { Render } from '../Render/Render.js';
import { PageCollection } from './PageCollection.js';
import { PageFlip } from '../PageFlip.js';
import { PageDensity } from '../Page/Page.js';
export class ImagePageCollection extends PageCollection {
    imagesHref;
    constructor(app, render, imagesHref){
        super(app, render);
        this.imagesHref = imagesHref;
    }
    load() {
        for (const href of this.imagesHref){
            const page = new ImagePage(this.render, href, PageDensity.SOFT);
            page.load();
            this.pages.push(page);
        }
        this.createSpread();
    }
}
