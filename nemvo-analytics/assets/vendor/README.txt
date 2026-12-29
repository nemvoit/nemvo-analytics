Third-party files bundled with Nemvo Analytics, so that browsers load nothing
from a CDN or any other site. All are unmodified copies of the published
packages unless noted.

chart/chart.umd.min.js              chart.js 4.5.1               MIT        https://github.com/chartjs/Chart.js
                                    (includes @kurkle/color 0.3.2, MIT; text at the end of chart/LICENSE-chart.js.txt)
chart/chartjs-chart-geo.umd.min.js  chartjs-chart-geo 4.3.6      MIT        https://github.com/sgratzl/chartjs-chart-geo
                                    (includes d3-array 3.2.4, d3-color 3.1.0, d3-geo 3.1.1, d3-interpolate 3.0.1,
                                    d3-scale-chromatic 3.1.0 and topojson-client 3.1.0, ISC: the versions of its
                                    yarn.lock at tag v4.3.6; texts in chart/LICENSE-d3-and-topojson.txt)
chart/chartjs-chart-matrix.min.js   chartjs-chart-matrix 3.1.0   MIT        https://github.com/kurkle/chartjs-chart-matrix
countries.json                      world-atlas 2.0.2            ISC        https://github.com/topojson/world-atlas
                                    Natural Earth 1:50m countries (public domain), simplified with
                                    topojson-simplify (quantile 0.5) and re-quantized to 1e4. Country ids
                                    were changed from ISO numeric to ISO alpha-2 codes; the "land" object
                                    was removed.
cap/                                @cap.js/widget 0.1.63 and @cap.js/wasm 0.0.8 (Apache-2.0),
                                    HashWX in hashwx.wasm (LGPL-3.0), pako 2.1.0 (MIT, Zlib).
                                    Exact sources in cap/README.txt.

License texts are in the LICENSE-*.txt files next to each component.
