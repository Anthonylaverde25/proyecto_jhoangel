<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Company;
use App\Models\WorkTemplate;
use Illuminate\Database\Seeder;

class WorkTemplateSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $companies = Company::all();

        foreach ($companies as $company) {
            // Seed some templates for each company
            WorkTemplate::updateOrCreate(
                ['company_id' => $company->id, 'code' => 'ING-01'],
                [
                    'category' => 'ENTRY',
                    'title' => 'Ingreso de Compra Directa',
                    'description' => 'Registro básico de ingreso con datos de proveedor y pesaje inicial.',
                    'status' => 'active',
                    'schema_definition' => [
                        'header_fields' => [
                            [
                                'name' => 'lote',
                                'label' => 'Nombre del Lote Propio',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => "Nombre del lote interno propio donde se ingresarán los animales. Ej: LOTE 104, RECRIA 2. Puede estar en blanco si se usa lote del proveedor.",
                            ],
                            [
                                'name' => 'activity',
                                'label' => 'Actividad del Lote (Destino)',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => "Actividad productiva del lote propio de destino (ej: 'CRIA', 'RECRIA', 'INVERNADA', 'Cría', 'Recría', 'Invernada'). Extraer el nombre o código tal como figure en la cabecera.",
                            ],
                            [
                                'name' => 'provider_name',
                                'label' => 'Nombre del Proveedor / Vendedor',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Nombre o razón social del vendedor/proveedor de la tropa.',
                            ],
                            [
                                'name' => 'provider_cuit',
                                'label' => 'CUIT del Proveedor / Vendedor',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Formato de 11 dígitos con o sin guiones. Ej: 30-12345678-9',
                            ],
                            [
                                'name' => 'provider_farm_name',
                                'label' => 'Establecimiento de Origen (Campo Vendedor)',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Nombre del campo, finca o establecimiento de origen del proveedor. Ej: Establecimiento Norte, La Porteña',
                            ],
                            [
                                'name' => 'provider_renspa',
                                'label' => 'RENSPA de Origen',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'RENSPA del establecimiento de origen del proveedor. Formato XX.XXX.X.XXXXX/XX',
                            ],
                            [
                                'name' => 'provider_batch_name',
                                'label' => 'Lote de Origen (Proveedor)',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Nombre o código de lote/tropa externa de origen asignada por el proveedor. Ej: TROPA-492',
                            ],
                            [
                                'name' => 'guia_dte',
                                'label' => 'N° de DTE / Guía de Traslado',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Número de documento de tránsito electrónico o remito',
                            ],
                            [
                                'name' => 'entry_date',
                                'label' => 'Fecha de Ingreso',
                                'type' => 'date',
                                'required' => true,
                                'default' => 'today',
                                'ai_hint' => 'Fecha en el encabezado (DD/MM/AAAA o AAAA-MM-DD)',
                            ],
                        ],
                        'table_columns' => [
                            [
                                'name' => 'caravana',
                                'label' => 'Caravana / Tag',
                                'type' => 'string',
                                'required' => true,
                                'validation' => [
                                    'rules' => ['required', 'string', 'max:30'],
                                ],
                                'ai_hint' => 'Número visible o código de caravana/botón. Ej: 1024, 058, AR-492',
                            ],
                            [
                                'name' => 'category',
                                'label' => 'Categoría / Subcategoría',
                                'type' => 'string',
                                'required' => true,
                                'validation' => [
                                    'rules' => ['required', 'string'],
                                ],
                                'ai_hint' => "Texto manuscrito completo de categoría (ej: 'VACA', 'TORO', 'NOVILLO', 'VAQUILLONA REPOSICION', 'VACA CUT', 'TERNERA'). Extraer el texto completo tal como está escrito.",
                            ],
                            [
                                'name' => 'sex',
                                'label' => 'Sexo',
                                'type' => 'string',
                                'required' => false,
                                'options' => [
                                    ['value' => 'M', 'label' => 'Macho'],
                                    ['value' => 'H', 'label' => 'Hembra'],
                                ],
                                'validation' => [
                                    'rules' => ['nullable', 'in:M,H'],
                                ],
                                'ai_hint' => 'M = Macho, H = Hembra. Si falta o está vacío, se inferirá automáticamente de la categoría.',
                            ],
                            [
                                'name' => 'breed',
                                'label' => 'Raza / Pelaje',
                                'type' => 'string',
                                'required' => false,
                                'validation' => [
                                    'rules' => ['nullable', 'string'],
                                ],
                                'ai_hint' => 'Angus Negro, Angus Colorado, Hereford, Brangus Colorado, Braford, Cruza Careta, Holando Overo, etc. Extraer el texto completo de la celda única.',
                            ],
                            [
                                'name' => 'teeth',
                                'label' => 'Dentición',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'DL (0), 2D (2), 4D (4), 6D (6), 8D (8), Diente de Leche, Boca Llena, Media Boca. Extraer texto tal como está escrito.',
                            ],
                            [
                                'name' => 'entry_weight',
                                'label' => 'Peso Ingreso (Kg)',
                                'type' => 'number',
                                'required' => false,
                                'validation' => [
                                    'rules' => ['nullable', 'numeric', 'min:30', 'max:1500'],
                                ],
                                'ai_hint' => 'Peso individual de balanza en kilogramos',
                            ],
                            [
                                'name' => 'observations',
                                'label' => 'Observaciones',
                                'type' => 'text',
                                'required' => false,
                                'validation' => [
                                    'rules' => ['nullable', 'string', 'max:500'],
                                ],
                                'ai_hint' => 'Defectos físicos, marcas líquidas o notas sanitarias',
                            ],
                        ],
                    ],
                ]
            );

            WorkTemplate::updateOrCreate(
                ['company_id' => $company->id, 'code' => 'OP-01'],
                [
                    'category' => 'WEIGHT',
                    'title' => 'Control Mensual de Lotes',
                    'description' => 'Planilla para el pesaje de rutina mensual de tropas en recría.',
                    'status' => 'active'
                ]
            );

            // OP-02 was a placeholder: category and title only, with no schema, no
            // processing channel and no printable component. CACT-01 supersedes it and
            // covers far more, so it is archived instead of left listed and inert.
            WorkTemplate::updateOrCreate(
                ['company_id' => $company->id, 'code' => 'OP-02'],
                [
                    'category' => 'ACTIVITY',
                    'title' => 'Transferencia a Invernada',
                    'description' => 'Reemplazada por CACT-01 (Cambio de Actividad de Hacienda).',
                    'status' => 'archived'
                ]
            );

            WorkTemplate::updateOrCreate(
                ['company_id' => $company->id, 'code' => 'MON-01'],
                [
                    'category' => 'REPRODUCTIVE',
                    'title' => 'Servicio de Monta y Entore a Campo',
                    'description' => 'Planilla oficial de asignación y control zootécnico de vientres en entore con padrillos.',
                    'status' => 'active',
                    'schema_definition' => [
                        'header_fields' => [
                            [
                                'name' => 'lote',
                                'label' => 'Lote de Servicio (Destino)',
                                'type' => 'string',
                                'required' => true,
                                'ai_hint' => 'Nombre o código del lote de entore/reproducción.'
                            ],
                            [
                                'name' => 'service_type',
                                'label' => 'Modalidad de Entore',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Colectivo, Rotación o Individual.'
                            ],
                            [
                                'name' => 'planned_start_date',
                                'label' => 'Fecha Inicio Planificada',
                                'type' => 'date',
                                'required' => false,
                                'ai_hint' => 'Fecha programada de inicio del entore.'
                            ]
                        ],
                        'table_columns' => [
                            [
                                'name' => 'caravana',
                                'label' => 'Caravana Vientre',
                                'type' => 'string',
                                'required' => true,
                                'validation' => [
                                    'rules' => ['required', 'string', 'max:30']
                                ],
                                'ai_hint' => 'Número visible o código de caravana de la hembra.'
                            ],
                            [
                                'name' => 'category',
                                'label' => 'Categoría',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Vaca o Vaquillona.'
                            ],
                            [
                                'name' => 'body_condition',
                                'label' => 'Condición Corporal (1-5)',
                                'type' => 'number',
                                'required' => false,
                                'validation' => [
                                    'rules' => ['nullable', 'numeric', 'min:1', 'max:5']
                                ],
                                'ai_hint' => 'Puntuación zootécnica de condición corporal.'
                            ],
                            [
                                'name' => 'sire_caravan',
                                'label' => 'Toro Asignado / Detectado',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Caravana del toro que realizó el servicio o monta.'
                            ],
                            [
                                'name' => 'service_date',
                                'label' => 'Fecha de Monta',
                                'type' => 'date',
                                'required' => false,
                                'ai_hint' => 'Fecha observada de monta o servicio.'
                            ],
                            [
                                'name' => 'observations',
                                'label' => 'Observaciones',
                                'type' => 'text',
                                'required' => false,
                                'ai_hint' => 'Notas zootécnicas o comportamiento.'
                            ]
                        ]
                    ]
                ]
            );

            WorkTemplate::updateOrCreate(
                ['company_id' => $company->id, 'code' => 'REP-01'],
                [
                    'category' => 'REPRODUCTIVE',
                    'title' => 'Planilla de Tacto y Ecografía',
                    'description' => 'Registro de diagnóstico de gestación, tacto rectal y ecografía.',
                    'status' => 'active',
                    'schema_definition' => [
                        [
                            'name' => 'caravana',
                            'label' => 'Caravana',
                            'type' => 'string',
                            'required' => true,
                            'validation' => [
                                'rules' => ['required', 'alpha_num']
                            ]
                        ],
                        [
                            'name' => 'category',
                            'label' => 'Categoría',
                            'type' => 'string',
                            'required' => true,
                            'validation' => [
                                'rules' => ['required']
                            ]
                        ],
                        [
                            'name' => 'diagnosis',
                            'label' => 'Diagnóstico',
                            'type' => 'select',
                            'required' => true,
                            'options' => [
                                ['value' => 'PREGNANT', 'label' => 'Preñada'],
                                ['value' => 'EMPTY', 'label' => 'Vacía']
                            ],
                            'validation' => [
                                'rules' => ['required']
                            ]
                        ],
                        [
                            'name' => 'gestational_stage',
                            'label' => 'Estadio Estimado',
                            'type' => 'select',
                            'required' => false,
                            'options' => [
                                ['value' => 'CABEZA', 'label' => 'Cabeza'],
                                ['value' => 'CUERPO', 'label' => 'Cuerpo'],
                                ['value' => 'COLA', 'label' => 'Cola']
                            ],
                            'validation' => [
                                'rules' => ['nullable']
                            ]
                        ],
                        [
                            'name' => 'observations',
                            'label' => 'Observaciones',
                            'type' => 'text',
                            'required' => false
                        ]
                    ]
                ]
            );

            // Seed TOR-01: Planilla Oficial de Revisación Andrológica y Sanitaria en Manga
            WorkTemplate::updateOrCreate(
                ['company_id' => $company->id, 'code' => 'TOR-01'],
                [
                    'category' => 'REPRODUCTIVE',
                    'title' => 'Revisación Andrológica y Muestreo en Manga',
                    'description' => 'Evaluación andrológica en corral (CE, CC, aplomos) y doble muestreo de raspaje prepucial (ETS) y serología de sangre.',
                    'status' => 'active',
                    'schema_definition' => [
                        'header_fields' => [
                            [
                                'name' => 'farm_name',
                                'label' => 'Establecimiento / Campo',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Nombre del campo o finca donde se realiza la manga. Ej: Establecimiento El Ombú',
                            ],
                            [
                                'name' => 'renspa',
                                'label' => 'RENSPA',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'RENSPA del establecimiento del rodeo de toros.',
                            ],
                            [
                                'name' => 'evaluation_date',
                                'label' => 'Fecha de Manga',
                                'type' => 'date',
                                'required' => true,
                                'default' => 'today',
                                'ai_hint' => 'Fecha en que se pasó la torada por manga (DD/MM/AAAA)',
                            ],
                            [
                                'name' => 'veterinarian_name',
                                'label' => 'Médico Veterinario Actuante',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Nombre del profesional veterinario que firma la planilla.',
                            ],
                            [
                                'name' => 'veterinarian_license',
                                'label' => 'Matrícula Profesional (MP)',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Número de matrícula profesional o registro colegiado.',
                            ],
                            [
                                'name' => 'sample_round',
                                'label' => 'Ronda de Raspaje',
                                'type' => 'number',
                                'required' => false,
                                'default' => 1,
                                'ai_hint' => 'Número de raspaje prepucial seriado (1 o 2).',
                            ],
                        ],
                        'table_columns' => [
                            [
                                'name' => 'caravana',
                                'label' => 'Caravana / Toro',
                                'type' => 'string',
                                'required' => true,
                                'ai_hint' => 'Identificador o número de caravana visible del toro (ej: TR-001, 482, 105).',
                            ],
                            [
                                'name' => 'ce_cm',
                                'label' => 'Circunferencia Escrotal (cm)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Medida en centímetros con cinta métrica (ej: 34.5, 36.0, 38). Umbral mínimo Carrillo: 28.0 cm.',
                            ],
                            [
                                'name' => 'bcs',
                                'label' => 'Condición Corporal (1 a 5)',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Puntaje de CC escala 1 a 5 (ej: 2.5, 3.0, 3.5, 4.0). Óptimo servicio: 3.0 a 3.5.',
                            ],
                            [
                                'name' => 'libido',
                                'label' => 'Líbido',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'BAJA, MEDIA, ALTA, MUY_ALTA (o marcas B, M, A, MA).',
                            ],
                            [
                                'name' => 'aplomos',
                                'label' => 'Aplomos & Locomoción',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Correctos, lesión podal, tarso, garrón recto, infosura, etc.',
                            ],
                            [
                                'name' => 'scrape_collected',
                                'label' => 'Raspaje ETS Tomado',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Indica si se extrajo raspaje prepucial (SI / NO / X / [X]).',
                            ],
                            [
                                'name' => 'scrape_tube',
                                'label' => 'N° Tubo Raspaje',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Identificador del tubo de raspaje prepucial (ej: R-01, 1, Tubo 1).',
                            ],
                            [
                                'name' => 'serology_collected',
                                'label' => 'Serología Sangre Tomada',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Indica si se extrajo muestra de sangre para serología (SI / NO / X / [X]).',
                            ],
                            [
                                'name' => 'serology_tube',
                                'label' => 'N° Tubo Serología',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Identificador del tubo de sangre vacutainer (ej: S-01, 1, Tubo S1).',
                            ],
                            [
                                'name' => 'physical_verdict',
                                'label' => 'Dictamen Físico en Manga',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'APTO, RECHAZO, EN TRATAMIENTO según examen andrológico y locomotor.',
                            ],
                            [
                                'name' => 'observations',
                                'label' => 'Observaciones Clínicas',
                                'type' => 'text',
                                'required' => false,
                                'ai_hint' => 'Cualquier nota adicional, asimetría testicular, prepucio o tratamiento.',
                            ],
                        ],
                    ],
                ]
            );

            // Seed LSER-01 (Potreros 2.8): planilla de una orden de servicio planificada. Sale
            // preimpresa con la orden, el potrero, los toros y los vientres de cada lote servido;
            // en la manga se tacha y se agrega. Al cargarse inicia esa orden.
            WorkTemplate::updateOrCreate(
                ['company_id' => $company->id, 'code' => 'LSER-01'],
                [
                    'category' => 'REPRODUCTIVE',
                    'title' => 'Inicio de Servicio — Orden Planificada',
                    'description' => 'Se imprime desde una orden de servicio natural planificada: orden, potrero, toros y vientres de cada lote vienen preimpresos. En la manga se tachan los que no salen y se agregan los que faltan. Al cargarse inicia la orden con los toros anotados; los vientres no se mueven.',
                    'status' => 'active',
                    'schema_definition' => [
                        'header_fields' => [
                            [
                                'name' => 'service_order_id',
                                'label' => 'ID de la Orden',
                                'type' => 'integer',
                                'required' => true,
                                'ai_hint' => 'Número de ID de la orden de servicio, preimpreso junto al código de la orden en el encabezado (ej: "ID 15").',
                            ],
                            [
                                'name' => 'orden',
                                'label' => 'Orden de Servicio',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Código de la orden preimpreso en el encabezado. Ej: SO-2026-956.',
                            ],
                            [
                                'name' => 'start_date',
                                'label' => 'Fecha de Salida de los Toros',
                                'type' => 'date',
                                'required' => true,
                                'default' => 'today',
                                'ai_hint' => 'Fecha escrita a mano del día en que los toros salieron con los vientres (DD/MM/AAAA).',
                            ],
                            [
                                'name' => 'potrero_id',
                                'label' => 'ID del Potrero',
                                'type' => 'integer',
                                'required' => false,
                                'ai_hint' => 'ID del potrero del servicio. Viene preimpreso; si está tachado y hay otro ID escrito a mano, leer el escrito.',
                            ],
                            [
                                'name' => 'potrero',
                                'label' => 'Potrero',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Nombre del potrero preimpreso (o el escrito a mano si el preimpreso está tachado).',
                            ],
                            [
                                'name' => 'toros',
                                'label' => 'Toros que Salieron',
                                'type' => 'string',
                                'required' => true,
                                'ai_hint' => 'Caravanas de los toros del recuadro TOROS, separadas por coma. Incluir las preimpresas NO tachadas y las escritas a mano en los renglones libres; omitir las tachadas. No son vientres de la tabla.',
                            ],
                            [
                                'name' => 'responsable',
                                'label' => 'Responsable / Firma',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Nombre de quien controla la manga al iniciar el servicio.',
                            ],
                            [
                                'name' => 'observaciones',
                                'label' => 'Observaciones',
                                'type' => 'text',
                                'required' => false,
                                'ai_hint' => 'Notas generales de la orden.',
                            ],
                        ],
                        'table_columns' => [
                            [
                                'name' => 'caravana',
                                'label' => 'Caravana del Vientre',
                                'type' => 'string',
                                'required' => true,
                                'ai_hint' => 'Caravana del vientre, preimpresa o escrita a mano en los renglones libres, una por fila. Omitir las filas tachadas y las vacías.',
                            ],
                            [
                                'name' => 'lote_id',
                                'label' => 'Lote (ID)',
                                'type' => 'integer',
                                'required' => false,
                                'ai_hint' => 'ID del lote del vientre: preimpreso en las filas de la orden, escrito a mano en los renglones libres. Sólo el número.',
                            ],
                            [
                                'name' => 'observations',
                                'label' => 'Observaciones',
                                'type' => 'text',
                                'required' => false,
                                'ai_hint' => 'Notas de la manga sobre ese vientre.',
                            ],
                        ],
                    ],
                ]
            );

            // Seed DEST-01: Destete de crías al pie. Cumple una orden de destete (su código va en el
            // encabezado) o, impresa en blanco, genera la orden al confirmarse. Destino único (el
            // lote del encabezado) o por animal (columna Lote destino), y C/S nueva por cría.
            WorkTemplate::updateOrCreate(
                ['company_id' => $company->id, 'code' => 'DEST-01'],
                [
                    'category' => 'WEANING',
                    'title' => 'Destete y Conformación de Lote de Destete',
                    'description' => 'Desmadre de crías al pie. Una fila por cría, con peso de destete opcional. Cumple la orden de destete impresa en el encabezado. Destina las crías al lote de destete del encabezado o al de cada fila, existente o nuevo, puede cambiar su categoría y registra el movimiento de cada ternero.',
                    'status' => 'active',
                    'schema_definition' => [
                        'header_fields' => [
                            [
                                'name' => 'orden_destete',
                                'label' => 'Orden de Destete',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Código de la orden de destete, formato DS-AAAAMMDD-NNNN, impreso en el recuadro ORDEN DE DESTETE del encabezado. No confundir con DEST-01, que es el código de la planilla (recuadro TEMPLATE CODE). Si el recuadro está vacío, devolver vacío: la planilla se llenó sin orden.',
                            ],
                            [
                                'name' => 'lote_destete',
                                'label' => 'Lote de Destete (todas las crías)',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Nombre del lote de destete al que van TODAS las crías, impreso o escrito a mano en el recuadro destacado del encabezado. Ej: Destete Marzo 2026. Si el recuadro dice "— por animal —", la planilla usa la columna de destino por fila: devolver vacío.',
                            ],
                            [
                                'name' => 'sistema_manejo',
                                'label' => 'Sistema de Manejo del Lote de Destete',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Casillero marcado: CORRAL (encierre) o PASTURA (a campo), del lote de destete del encabezado. Puede estar vacío.',
                            ],
                            [
                                'name' => 'fecha_destete',
                                'label' => 'Fecha de Destete',
                                'type' => 'date',
                                'required' => true,
                                'default' => 'today',
                                'ai_hint' => 'Fecha en que se desmadran las crías (DD/MM/AAAA).',
                            ],
                            [
                                'name' => 'tipo_destete',
                                'label' => 'Tipo de Destete',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Casillas marcadas entre TRADICIONAL, ANTICIPADO y PRECOZ. Si hay más de una marcada, devolver TODAS separadas por coma (ej.: "ANTICIPADO, PRECOZ"); nunca elegir una. Vacío si no hay ninguna marcada.',
                            ],
                            [
                                'name' => 'lote_origen',
                                'label' => 'Lote de Cría (Origen)',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Nombre del lote de vacas con cría al pie de donde salen los terneros. Con crías de varios lotes dice "Varios". Puede estar vacío.',
                            ],
                            [
                                'name' => 'responsable',
                                'label' => 'Responsable / Firma',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Nombre de quien hace el destete en la manga.',
                            ],
                            [
                                'name' => 'hoja_numero',
                                'label' => 'Hoja N°',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Número de hoja del recuadro "Hoja N de M" (el N).',
                            ],
                            [
                                'name' => 'hoja_total',
                                'label' => 'De (total de hojas)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Total de hojas del recuadro "Hoja N de M" (el M).',
                            ],
                            [
                                'name' => 'observaciones',
                                'label' => 'Observaciones',
                                'type' => 'text',
                                'required' => false,
                                'ai_hint' => 'Notas generales del destete.',
                            ],
                        ],
                        'table_columns' => [
                            [
                                'name' => 'caravana',
                                'label' => 'Caravana de la Cría',
                                'type' => 'string',
                                'required' => true,
                                'ai_hint' => 'Caravana del ternero, impresa o escrita a mano. Ignorar filas vacías.',
                            ],
                            [
                                'name' => 'caravana_madre',
                                'label' => 'Caravana de la Madre',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Caravana de la vaca. Puede estar impresa o vacía.',
                            ],
                            [
                                'name' => 'categoria',
                                'label' => 'C/S actual',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Categoría ACTUAL de la cría, impresa en gris por el sistema. Ej: Ternero. Sólo sirve para encontrar la cría.',
                            ],
                            [
                                'name' => 'cs_nueva',
                                'label' => 'C/S nueva',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Columna "C/S nueva": categoría o subcategoría NUEVA de la cría, escrita a mano o impresa. Puede traer sólo la categoría (Novillito), sólo la subcategoría (Reposición) o ambas separadas por barra (Vaquillona / Reposición). Si está vacía o tiene un guion, devolver vacío.',
                            ],
                            [
                                'name' => 'peso',
                                'label' => 'Peso Destete (kg)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Peso de balanza en kg, escrito a mano. Puede estar vacío. Ej: 172, 185.5',
                            ],
                            [
                                'name' => 'lote_destino',
                                'label' => 'Lote de Destete (por cría)',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Lote de destete de ESTA cría, impreso o escrito a mano. Sólo existe cuando la planilla usa destino por animal. Si está vacío, devolver vacío: NO completar con el encabezado.',
                            ],
                            [
                                'name' => 'manejo',
                                'label' => 'M',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Celda angosta de UNA letra manuscrita, a la derecha del lote de destete de la fila: C = corral, P = pastura. Es el sistema de manejo del LOTE de esta fila. Si está vacía, devolver vacío.',
                            ],
                            [
                                'name' => 'observations',
                                'label' => 'Observaciones',
                                'type' => 'text',
                                'required' => false,
                                'ai_hint' => 'Notas de la manga sobre la cría.',
                            ],
                        ],
                    ],
                ]
            );

            // Seed CACT-01: cambio de actividad con pesaje en la manga. A diferencia de
            // la transferencia por pantalla, la planilla registra mediciones del día, y
            // admite un destino único o un destino por animal.
            WorkTemplate::updateOrCreate(
                ['company_id' => $company->id, 'code' => 'CACT-01'],
                [
                    'category' => 'ACTIVITY',
                    'title' => 'Cambio de Actividad de Hacienda',
                    'description' => 'Movimiento de animales de un lote a otro con cambio de actividad productiva. Una fila por cabeza, con el peso de entrada a la nueva actividad y la dentición. Admite un destino único o un destino por animal.',
                    'status' => 'active',
                    'schema_definition' => [
                        'header_fields' => [
                            [
                                'name' => 'actividad_origen',
                                'label' => 'Actividad de Origen',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Actividad de la que salen los animales, impresa o escrita. Ej: Cría, Recría, Invernada. Puede estar vacía.',
                            ],
                            [
                                'name' => 'actividad_destino',
                                'label' => 'Actividad de Destino',
                                'type' => 'string',
                                'required' => true,
                                'ai_hint' => 'Actividad a la que pasan los animales, una sola para toda la planilla y todas sus hojas. Ej: Cría, Recría, Invernada. Todo lote de destino escrito en la planilla pertenece a esta actividad.',
                            ],
                            [
                                'name' => 'lote_origen',
                                'label' => 'Lote de Origen',
                                'type' => 'string',
                                'required' => true,
                                'ai_hint' => 'Nombre del lote del que salen los animales, en el recuadro destacado del encabezado.',
                            ],
                            [
                                'name' => 'lote_destino',
                                'label' => 'Lote de Destino (todos)',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Nombre del lote al que van TODOS los animales. Queda vacío cuando la planilla usa la columna de destino por animal.',
                            ],
                            [
                                'name' => 'fecha_movimiento',
                                'label' => 'Fecha del Movimiento',
                                'type' => 'date',
                                'required' => true,
                                'default' => 'today',
                                'ai_hint' => 'Fecha en que se hace el cambio de actividad y el pesaje (DD/MM/AAAA).',
                            ],
                            [
                                'name' => 'sistema_manejo',
                                'label' => 'Sistema de Manejo',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Casillero marcado: CORRAL (encierre) o PASTURA (a campo). Puede estar vacío.',
                            ],
                            [
                                'name' => 'total_cabezas',
                                'label' => 'Total de Cabezas',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Cantidad total de animales escrita en el recuadro de resumen. Puede estar vacía.',
                            ],
                            [
                                'name' => 'peso_total',
                                'label' => 'Peso Total de la Tropa (kg)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Kilos totales escritos en el recuadro de resumen. Puede estar vacío.',
                            ],
                            [
                                'name' => 'responsable',
                                'label' => 'Responsable / Firma',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Nombre de quien hace el trabajo en la manga.',
                            ],
                            [
                                'name' => 'hoja_numero',
                                'label' => 'Hoja N°',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Número de hoja del recuadro "Hoja N de M" (el N).',
                            ],
                            [
                                'name' => 'hoja_total',
                                'label' => 'De (total de hojas)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Total de hojas del recuadro "Hoja N de M" (el M).',
                            ],
                            [
                                'name' => 'orden_transferencia',
                                'label' => 'Orden de Transferencia',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Código de la orden de transferencia, formato TR-AAAAMMDD-NNNN, impreso en el recuadro del encabezado. Puede estar vacío si la planilla se llenó sin orden.',
                            ],
                            [
                                'name' => 'observaciones',
                                'label' => 'Observaciones',
                                'type' => 'text',
                                'required' => false,
                                'ai_hint' => 'Notas generales del movimiento.',
                            ],
                        ],
                        'table_columns' => [
                            [
                                'name' => 'caravana',
                                'label' => 'Caravana',
                                'type' => 'string',
                                'required' => true,
                                'ai_hint' => 'Número o código de caravana, impreso o manuscrito. Ignorar filas vacías.',
                            ],
                            [
                                'name' => 'peso_actual',
                                'label' => 'Peso Actual (kg)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Peso de balanza del día, en kg. Es el peso con el que el animal entra a la nueva actividad. Puede estar vacío. Ej: 248, 305.5',
                            ],
                            [
                                'name' => 'sexo',
                                'label' => 'Sexo',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Grupo SEXO de ESTA fila: dos subcolumnas con UNA casilla cada una, con encabezado MACHO y HEMBRA. Una casilla cuenta sólo si tiene una X o tilde de tinta encima. Devolver M si está marcada la casilla bajo MACHO, H si está marcada la de HEMBRA, M, H si están marcadas las dos, y vacío si ninguna está marcada. No deducirlo de la caravana ni de otras filas.',
                            ],
                            [
                                'name' => 'categoria',
                                'label' => 'Categoría',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Categoría ACTUAL del animal, impresa en gris por el sistema en formato C/S. Ej: Ternero, Vaquillona / Reposición.',
                            ],
                            [
                                // Only printed when the order says the category changes. The
                                // ai-agent appends the catalog to this hint when it loads the schema.
                                'name' => 'cs_nueva',
                                'label' => 'C/S Nueva',
                                'type' => 'string',
                                'required' => false,
                                'catalog' => 'animal_categories',
                                'ai_hint' => 'Columna "C/S nueva": categoría o subcategoría NUEVA del animal, escrita a mano o impresa. Puede traer sólo la categoría (Novillito), sólo la subcategoría (Reposición) o ambas separadas por barra (Vaquillona / Reposición). Si está vacía o tiene un guion, devolver vacío.',
                            ],
                            [
                                'name' => 'dientes',
                                'label' => 'Dentición',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'DL (0), 2D, 4D, 6D, 8D, Boca Llena. Extraer el texto tal como está. Si la celda está vacía, devolver vacío: no completar con cero.',
                            ],
                            [
                                'name' => 'lote_destino',
                                'label' => 'Lote Destino',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Lote al que va ESTE animal, siempre un lote de la actividad de destino del encabezado. Sólo se completa cuando la planilla usa destino por animal; si está vacío vale el lote del encabezado.',
                            ],
                            [
                                'name' => 'manejo',
                                'label' => 'M',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Celda angosta de UNA letra manuscrita, a la derecha del lote destino: C = corral, P = pastura. Es el sistema de manejo del LOTE DESTINO de esta fila, no del animal. Si está vacía, devolver vacío: no completar.',
                            ],
                            [
                                'name' => 'observations',
                                'label' => 'Observaciones',
                                'type' => 'text',
                                'required' => false,
                                'ai_hint' => 'Notas de la manga sobre el animal.',
                            ],
                        ],
                    ],
                ]
            );

            // Seed PAR-01: calving round sheet, black on white (~8 mm rows, 16 portrait / 12
            // landscape). Fulfils a birth order (code PA-...) over one or several rounds, or creates
            // one on confirming when printed blank. No destination column: the calf enters its
            // mother's batch. No sire or teeth columns: sire is confirmed in review, teeth start at
            // 0. Four atomic outcome boxes (V, NM, M, N) + two sex boxes (M, H) + optional breed mode
            // strip (CODE A-D or FIXED) + closing control checksum at the foot.
            WorkTemplate::updateOrCreate(
                ['company_id' => $company->id, 'code' => 'PAR-01'],
                [
                    'category' => 'BIRTH',
                    'title' => 'Planilla de Parición',
                    'description' => 'Recorrida de parición en blanco y negro (16 filas por página vertical, 12 en horizontal). Una fila por vientre preñado con 4 casillas de resultado (Parió V, Nació muerto NM, Murió M, Atrasada N), caravana de la cría (opcional, 10 dígitos sobre marcas guía), 2 casillas de sexo (M y H), peso (opcional), raza y pelaje o código de raza (opcional según franja superior RAZA FIJA / RAZA · ANOTAR CÓDIGO), fecha de nacimiento y casilla Fuera de orden (habilitada sólo en las 4 filas libres grises del final). Debajo de la casilla Atrasada (N) puede aparecer impreso en gris "N dd/mm" o "FPP venc." (no son marcas). En el encabezado figuran el lote o lotes a recorrer (LOTE A RECORRER / LOTES A RECORRER), la franja de raza (si aplica), y al pie el Control de Cierre y Observaciones de la recorrida.',
                    'status' => 'active',
                    'schema_definition' => [
                        'header_fields' => [
                            [
                                'name' => 'orden_paricion',
                                'label' => 'Orden de Parición',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Código de la orden de parición, formato PA-AAAAMMDD-NNNN, impreso en el recuadro ORDEN DE PARICIÓN del encabezado. No confundir con PAR-01, que es el código de la planilla. Vacío si dice BORRADOR o si la planilla se imprimió en blanco.',
                            ],
                            [
                                'name' => 'lote',
                                'label' => 'Lote(s) a recorrer',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Nombres de los lotes impresos en la franja LOTE A RECORRER o LOTES A RECORRER del encabezado (L1, L2…). Puede estar vacío en planillas en blanco.',
                            ],
                            [
                                'name' => 'fecha_recorrida',
                                'label' => 'Fecha de Recorrida',
                                'type' => 'date',
                                'required' => false,
                                'ai_hint' => 'Fecha manuscrita en el recuadro FECHA DE RECORRIDA (DD/MM/AAAA). Es informativa: NO copiarla a la fecha de nacimiento de las filas.',
                            ],
                            [
                                'name' => 'responsable',
                                'label' => 'Responsable / Firma',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Nombre del responsable impreso o escrito en el recuadro RESPONSABLE / FIRMA del encabezado.',
                            ],
                            [
                                'name' => 'raza_modo',
                                'label' => 'Modo de raza impreso',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Si debajo del encabezado existe una franja de raza: devolver "FIJA" si dice RAZA FIJA · NO ANOTAR, o "CODIGO" si dice RAZA · ANOTAR CÓDIGO. Vacío si la hoja no tiene esa franja (modo Escritas).',
                            ],
                            [
                                'name' => 'raza_leyenda',
                                'label' => 'Leyenda de raza impresa',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Texto literal impreso en la franja de raza debajo del encabezado (sin la etiqueta negra): si es FIJA el nombre de raza y pelaje (ej: "Angus Negro"); si es CODIGO la lista de códigos tal cual (ej: "A = Angus Negro · B = Brangus Colorado"). Vacío si no existe franja de raza.',
                            ],
                            [
                                'name' => 'hoja_numero',
                                'label' => 'Hoja N°',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Número de hoja del recuadro "Hoja N de M" (el N).',
                            ],
                            [
                                'name' => 'hoja_total',
                                'label' => 'De (total de hojas)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Total de hojas del recuadro "Hoja N de M" (el M).',
                            ],
                            [
                                'name' => 'novedades_pagina',
                                'label' => 'Novedades marcadas en esta página',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Sólo en hojas intermedias (que no son la última): número escrito a mano en NOVEDADES MARCADAS EN ESTA PÁGINA al pie. Vacío si no existe o no se escribió.',
                            ],
                            [
                                'name' => 'total_v',
                                'label' => 'Control cierre: Parieron (V)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Número escrito a mano en la celda PARIERON (V) del recuadro de Control de Cierre al pie de la última hoja. Vacío si no existe o no se escribió.',
                            ],
                            [
                                'name' => 'total_nm',
                                'label' => 'Control cierre: Nació muerto (NM)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Número escrito a mano en la celda NACIÓ MUERTO (NM) del recuadro de Control de Cierre al pie de la última hoja. Vacío si no existe o no se escribió.',
                            ],
                            [
                                'name' => 'total_m',
                                'label' => 'Control cierre: Murió (M)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Número escrito a mano en la celda MURIÓ (M) del recuadro de Control de Cierre al pie de la última hoja. Vacío si no existe o no se escribió.',
                            ],
                            [
                                'name' => 'total_n',
                                'label' => 'Control cierre: Atrasada (N)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Número escrito a mano en la celda ATRASADA (N) del recuadro de Control de Cierre al pie de la última hoja. Vacío si no existe o no se escribió.',
                            ],
                            [
                                'name' => 'total_fuera_orden',
                                'label' => 'Control cierre: Fuera de orden',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Número escrito a mano en la celda FUERA DE ORDEN del recuadro de Control de Cierre al pie de la última hoja. Vacío si no existe o no se escribió.',
                            ],
                            [
                                'name' => 'observaciones',
                                'label' => 'Observaciones de la recorrida',
                                'type' => 'text',
                                'required' => false,
                                'ai_hint' => 'Texto escrito a mano en el recuadro OBSERVACIONES DE LA RECORRIDA al pie de la última hoja. Vacío si no existe o no se escribió.',
                            ],
                        ],
                        'table_columns' => [
                            [
                                'name' => 'caravana_madre',
                                'label' => 'Caravana de la Madre',
                                'type' => 'string',
                                'required' => true,
                                'ai_hint' => 'Caravana del vientre en la columna CARAVANA MADRE de ESTA fila (impresa por el sistema en órdenes, o manuscrita sobre 10 marcas guía en filas libres grises o planillas en blanco). Copiar exactamente dígitos/letras sin agregar ni quitar. Ignorar filas divisorias de lote y filas libres completamente vacías.',
                            ],
                            [
                                'name' => 'res_v',
                                'label' => 'Resultado: Parió (V)',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Subcolumna PARIÓ (V) bajo RESULTADO (X) de ESTA fila: UNA casilla cuadrada. Devolver "X" SOLO si esa casilla tiene una X o tilde de tinta encima, y vacío si está en blanco. NUNCA deducir "X" porque la fila tenga caravana de cría, sexo o fecha.',
                            ],
                            [
                                'name' => 'res_nm',
                                'label' => 'Resultado: Nació muerto (NM)',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Subcolumna NACIÓ MUERTO (NM) bajo RESULTADO (X) de ESTA fila: UNA casilla cuadrada. Devolver "X" SOLO si esa casilla tiene una X o tilde de tinta encima, y vacío si no.',
                            ],
                            [
                                'name' => 'res_m',
                                'label' => 'Resultado: Murió (M)',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Subcolumna MURIÓ (M) bajo RESULTADO (X) de ESTA fila: UNA casilla cuadrada. Devolver "X" SOLO si esa casilla tiene una X o tilde de tinta encima, y vacío si no.',
                            ],
                            [
                                'name' => 'res_n',
                                'label' => 'Resultado: Atrasada (N)',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Subcolumna ATRASADA (N) bajo RESULTADO (X) de ESTA fila: UNA casilla cuadrada. Devolver "X" SOLO si la casilla cuadrada tiene una X o tilde de tinta encima, y vacío si la casilla está limpia. IMPORTANTE: debajo de esa casilla puede haber un texto impreso en gris como "N dd/mm" o "FPP venc.": está impreso por la computadora, NO es una marca manuscrita, IGNORARLO.',
                            ],
                            [
                                'name' => 'caravana_cria',
                                'label' => 'Caravana de la Cría',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Caravana de la cría escrita a mano en CARAVANA CRÍA de ESTA fila (hasta 10 dígitos sobre marcas guía). Vacío si la hoja no tiene esta columna o está vacía.',
                            ],
                            [
                                'name' => 'sexo_m',
                                'label' => 'Sexo M',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Casilla M bajo el grupo SEXO (X) de ESTA fila: UNA casilla cuadrada. Devolver "X" si la casilla M tiene una X o tilde de tinta encima, y vacío si no. No deducirlo de la caravana ni de otras filas.',
                            ],
                            [
                                'name' => 'sexo_h',
                                'label' => 'Sexo H',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Casilla H bajo el grupo SEXO (X) de ESTA fila: UNA casilla cuadrada. Devolver "X" si la casilla H tiene una X o tilde de tinta encima, y vacío si no. No deducirlo de la caravana ni de otras filas.',
                            ],
                            [
                                'name' => 'peso',
                                'label' => 'Peso al Nacer (kg)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Peso de la cría en kg escrito a mano en PESO (KG) de ESTA fila (Ej: 32, 35.5). Vacío si la hoja no tiene columna Peso o está vacía.',
                            ],
                            [
                                'name' => 'raza',
                                'label' => 'Raza',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Columna RAZA de ESTA fila: lo escrito a mano COPIADO TAL CUAL — una letra código (A, B, C, D) o el nombre de la raza (Ej: Angus, Hereford, Brangus). Vacío si la hoja no tiene columna Raza o está vacía.',
                            ],
                            [
                                'name' => 'pelaje',
                                'label' => 'Pelaje',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Columna PELAJE de ESTA fila (si existe en la hoja): pelaje escrito a mano (Ej: Negro, Colorado, Pampa, Overo Negro). Vacío si la hoja no tiene columna Pelaje o está vacía.',
                            ],
                            [
                                'name' => 'fecha_nacimiento',
                                'label' => 'Fecha',
                                'type' => 'date',
                                'required' => false,
                                'ai_hint' => 'Columna FECHA de ESTA fila (DD/MM/AAAA), escrita a mano: es la fecha del parto o, si sólo está marcada ATRASADA (N), el día en que se constató que sigue sin parir. Si está vacía, devolver vacío: NO completar con la fecha de recorrida del encabezado.',
                            ],
                            [
                                'name' => 'fuera_de_orden',
                                'label' => 'Fuera de orden',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Última columna FUERA DE ORDEN (si existe en la hoja): en filas pre-impresas contiene un guion "—" impreso (no es marca); en las filas libres grises contiene una casilla cuadrada. Devolver "X" SOLO si la casilla tiene una X o tilde de tinta encima, y vacío si no. No deducirlo de que la caravana madre esté escrita a mano.',
                            ],
                        ],
                    ],
                ]
            );

            // TRI: Tarjeta de Registro Individual de Tropa, the SENASA document that travels with a
            // DTE and lists the caravan of each animal. Not a sheet of ours: it is never printed nor
            // listed in the gallery (EXTERNAL_DOCUMENT). Its schema only guides the AI when a TRI is
            // attached to the reception of a DTE, to fill in the caravans.
            WorkTemplate::updateOrCreate(
                ['company_id' => $company->id, 'code' => 'TRI'],
                [
                    'category' => 'EXTERNAL_DOCUMENT',
                    'title' => 'Tarjeta de Registro Individual de Tropa (SENASA)',
                    'description' => 'Documento oficial de SENASA que acompaña al DTE: encabezado con el N° de Tarjeta Individual de Tropa, RENSPA de origen, CUIG, titular y establecimiento, y una grilla numerada (It.) con Nro. Caravana, Código de barras, Carga y Desc. por animal. La grilla tiene dos columnas lado a lado (ítems 1 a 25 a la izquierda, 26 a 50 a la derecha) y un bloque inferior (51 a 55 y 56 a 60). Puede tener varias hojas ("Hoja N de M").',
                    'status' => 'active',
                    'schema_definition' => [
                        'header_fields' => [
                            [
                                'name' => 'tri_numero',
                                'label' => 'N° de Tarjeta Individual de Tropa',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Número del recuadro "Tarjeta Individual de Tropa N°", arriba a la derecha (ej: 0000000000000-0). Copiarlo tal cual.',
                            ],
                            [
                                'name' => 'renspa_origen',
                                'label' => 'RENSPA origen',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'RENSPA escrito después de "RENSPA origen:". Vacío si no se lee.',
                            ],
                            [
                                'name' => 'cuig',
                                'label' => 'CUIG',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Código después de "CUIG:". Vacío si no se lee.',
                            ],
                            [
                                'name' => 'titular',
                                'label' => 'Titular RENSPA',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Nombre después de "Titular RENSPA:".',
                            ],
                            [
                                'name' => 'establecimiento',
                                'label' => 'Establecimiento',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Nombre después de "Establecimiento:".',
                            ],
                            [
                                'name' => 'hoja_numero',
                                'label' => 'Hoja N°',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'El N de "Hoja N de M", arriba a la derecha de la grilla.',
                            ],
                            [
                                'name' => 'hoja_total',
                                'label' => 'De (total de hojas)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'El M de "Hoja N de M".',
                            ],
                        ],
                        // One row per item (It.) with something written. Reading order: the item number.
                        'table_columns' => [
                            [
                                'name' => 'item',
                                'label' => 'It.',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Número impreso en la columna It. de ESTE renglón (1 a 60). La grilla tiene dos columnas lado a lado: leer los ítems 1 a 25 a la izquierda y 26 a 50 a la derecha, y luego el bloque de abajo (51 a 60). Devolver los renglones ordenados por It. y omitir los que no tienen caravana escrita.',
                            ],
                            [
                                'name' => 'caravana',
                                'label' => 'Nro. Caravana',
                                'type' => 'string',
                                'required' => true,
                                'ai_hint' => 'Número escrito en la columna Nro. Caravana del mismo ítem. Copiar letras, números y guiones exactamente, sin espacios. No confundir con el Código de barras de la columna siguiente.',
                            ],
                            [
                                'name' => 'codigo_barras',
                                'label' => 'Cód. de barras',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Código de barras del mismo ítem, si está escrito. Vacío si no.',
                            ],
                        ],
                    ],
                ]
            );

            // Seed ING-02: Orden de Ingreso de Hacienda Externa. Es el documento de la compra: la
            // orden nace sin caravanas (llegan después con cada DTE), así que la hoja es el
            // encabezado de la compra más dos tablas vinculadas por N°: categorías con su sexo
            // (sólo Ternero marca el suyo) y razas por categoría. Se imprime desde una orden
            // (completa, con su destino) o en blanco, para llenarla en el remate y escanearla.
            WorkTemplate::updateOrCreate(
                ['company_id' => $company->id, 'code' => 'ING-02'],
                [
                    'category' => 'ENTRY',
                    'title' => 'Orden de Ingreso de Hacienda Externa',
                    'description' => 'Documento de la compra de una tropa externa (remate o compra directa): proveedor, CUIT, establecimiento de origen, RENSPA, fecha de compra y responsable; la tabla TROPA COMPRADA · CATEGORÍAS Y SEXO (renglones N° 1 a 4: categoría, cabezas, sexo sólo en Ternero con casillas M / H / Mixto, machos y hembras opcionales); la tabla RAZAS POR CATEGORÍA (renglones con letra A a F: Cat. N°, raza, pelaje y cabezas por raza opcional); peso aproximado y desbaste. Las caravanas se cargan después, con el DTE.',
                    'status' => 'active',
                    'schema_definition' => [
                        'header_fields' => [
                            [
                                'name' => 'orden_ingreso',
                                'label' => 'Orden de Ingreso',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Código de la orden de ingreso, formato EN-AAAAMMDD-NNNN, impreso en el recuadro ORDEN DE INGRESO. No confundir con ING-02, que es el código de la planilla. Vacío en una hoja en blanco.',
                            ],
                            [
                                'name' => 'proveedor',
                                'label' => 'Proveedor / Vendedor',
                                'type' => 'string',
                                'required' => true,
                                'ai_hint' => 'Nombre o razón social del vendedor o consignataria, escrito en PROVEEDOR / VENDEDOR.',
                            ],
                            [
                                'name' => 'cuit_proveedor',
                                'label' => 'CUIT del Proveedor',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'CUIT de 11 dígitos, con o sin guiones. Ej: 30-12345678-9.',
                            ],
                            [
                                'name' => 'establecimiento',
                                'label' => 'Establecimiento de Origen',
                                'type' => 'string',
                                'required' => true,
                                'ai_hint' => 'Nombre del campo o establecimiento de donde sale la hacienda.',
                            ],
                            [
                                'name' => 'renspa_origen',
                                'label' => 'RENSPA de Origen',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'RENSPA del establecimiento de origen. Formato XX.XXX.X.XXXXX/XX.',
                            ],
                            [
                                'name' => 'fecha_compra',
                                'label' => 'Fecha de Compra',
                                'type' => 'date',
                                'required' => true,
                                'ai_hint' => 'Fecha de la compra o del remate (DD/MM/AAAA).',
                            ],
                            [
                                'name' => 'responsable',
                                'label' => 'Responsable',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Nombre escrito en RESPONSABLE (OPCIONAL). Vacío si no se escribió.',
                            ],
                            // TROPA COMPRADA · CATEGORÍAS Y SEXO: up to four lines (N° 1 to 4).
                            ...array_merge(...array_map(fn (int $n) => [
                                [
                                    'name' => "categoria_{$n}",
                                    'label' => "Categoría {$n}",
                                    'type' => 'string',
                                    'required' => $n === 1,
                                    'ai_hint' => "Categoría del renglón N° {$n} de la tabla TROPA COMPRADA · CATEGORÍAS Y SEXO, tal como está escrita (Ternero, Vaquillona, Vaca Adulta, Novillito, Novillo, Torito, Toro). Vacío si el renglón está en blanco.",
                                ],
                                [
                                    'name' => "cabezas_{$n}",
                                    'label' => "Cabezas {$n}",
                                    'type' => 'number',
                                    'required' => $n === 1,
                                    'ai_hint' => "Cabezas del renglón N° {$n} de la tabla TROPA COMPRADA · CATEGORÍAS Y SEXO, número entero. Vacío si el renglón está en blanco.",
                                ],
                                [
                                    'name' => "sexo_{$n}",
                                    'label' => "Sexo {$n}",
                                    'type' => 'string',
                                    'required' => false,
                                    'ai_hint' => "Casilla marcada en la columna SEXO (SÓLO TERNERO) del renglón N° {$n}: devolver M, H o Mixto. Si hay más de una marcada, todas separadas por coma. Vacío si ninguna está marcada o si la celda dice «(fijo)».",
                                ],
                                [
                                    'name' => "machos_{$n}",
                                    'label' => "Machos {$n}",
                                    'type' => 'number',
                                    'required' => false,
                                    'ai_hint' => "Número escrito en MACHOS (OPC.) del renglón N° {$n}. Vacío si no se escribió o si dice —.",
                                ],
                                [
                                    'name' => "hembras_{$n}",
                                    'label' => "Hembras {$n}",
                                    'type' => 'number',
                                    'required' => false,
                                    'ai_hint' => "Número escrito en HEMBRAS (OPC.) del renglón N° {$n}. Vacío si no se escribió o si dice —.",
                                ],
                            ], range(1, 4))),
                            [
                                'name' => 'peso_aprox',
                                'label' => 'Peso Aproximado (kg)',
                                'type' => 'number',
                                'required' => true,
                                'ai_hint' => 'Peso aproximado por cabeza, en kg, escrito en PESO APROXIMADO (KG / CAB.).',
                            ],
                            [
                                'name' => 'desbaste',
                                'label' => 'Desbaste (%)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Porcentaje de desbaste, sin el signo %. Ej: 3,5. Vacío si no se escribió.',
                            ],
                            [
                                'name' => 'observaciones',
                                'label' => 'Observaciones',
                                'type' => 'text',
                                'required' => false,
                                'ai_hint' => 'Texto escrito en el recuadro OBSERVACIONES.',
                            ],
                        ],
                        // RAZAS POR CATEGORÍA: one row per written breed line (letters A to F).
                        'table_columns' => [
                            [
                                'name' => 'cat_nro',
                                'label' => 'Cat. N°',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Número de categoría (1 a 4) escrito en la columna CAT. N° de ESTE renglón de la tabla RAZAS POR CATEGORÍA. Si está impreso como «2 · Vaquillona», devolver 2. Vacío si no se escribió o dice «Toda la tropa».',
                            ],
                            [
                                'name' => 'raza',
                                'label' => 'Raza',
                                'type' => 'string',
                                'required' => true,
                                'ai_hint' => 'Raza de ESTE renglón (Angus, Hereford, Braford, Brangus, Holando, Shorthorn, Limousin, Cruza). Omitir los renglones sin raza.',
                            ],
                            [
                                'name' => 'pelaje',
                                'label' => 'Pelaje',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Pelaje del mismo renglón (Negro, Colorado, Pampa…). Vacío si no se escribió o dice —.',
                            ],
                            [
                                'name' => 'cabezas',
                                'label' => 'Cab. raza',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Número escrito en CAB. RAZA (OPC.) del mismo renglón. Vacío si no se escribió o dice —.',
                            ],
                        ],
                    ],
                ]
            );

            // ING-03: the receipt sheet of one DTE, an appendix of the ING-02, black on white: ~8 mm
            // lines (16 a page), one per head, where the chute writes the caravan (10 digits on soft
            // guides) and marks boxes — sex M/H on a troop of both sexes, the findings at arrival.
            // Category, breed and lot only get a column when the order (or the sheet's frozen lot
            // legend) leaves them to each animal, by code or in words. The closing control at the foot
            // is a checksum, never a block. The extraction copies what is written; the scan resolves
            // it against the order and the sheet.
            WorkTemplate::updateOrCreate(
                ['company_id' => $company->id, 'code' => 'ING-03'],
                [
                    'category' => 'ENTRY',
                    'title' => 'Recepción de DTE',
                    'description' => 'Anexo de la ING-02, hoja de recepción de un DTE en blanco y negro: renglones de unos 8 mm (16 por página), uno por cabeza, donde en la manga se escribe a mano la CARAVANA de cada animal (10 dígitos sobre marcas guía), su estado corporal (EST. CORP., 1 a 5), su peso (si la hoja es de peso por animal) y una X en las casillas de LESIÓN AL ARRIBO (OJO, OREJA, APLOMO). Según la orden, cada renglón puede tener además: CAT. o CATEGORÍA (si hay varias categorías), las casillas SEXO (X) M y H (terneros de ambos sexos), RAZA y PELAJE o RAZA por letra (si una categoría tiene varias razas) y LOTE con un código L1, L2… (si la hoja lo indica). La tabla TROPA DEL DTE del encabezado dice qué es FIJO y qué se ANOTA en cada categoría y a dónde va cada animal. Los renglones grises del final son libres. Al pie: el control de cierre (TOTAL RECIBIDAS o IDENTIFICADAS, MUERTOS / CAÍDOS EN VIAJE, o CARAVANAS EN ESTA PÁGINA) y OBSERVACIONES. Una hoja que identifica cabezas ya ingresadas sin caravana lo dice en el título de la tabla TROPA y trae la fecha impresa en LLEGARON EL. Cada hoja se identifica por la orden, el DTE, el número de hoja de recepción (R1, R2…) y "Hoja N de M"; puede estar en vertical u horizontal.',
                    'status' => 'active',
                    'schema_definition' => [
                        'header_fields' => [
                            [
                                'name' => 'orden_ingreso',
                                'label' => 'Orden de Ingreso',
                                'type' => 'string',
                                'required' => true,
                                'ai_hint' => 'Código de la orden de ingreso, formato EN-AAAAMMDD-NNNN, impreso en el recuadro ORDEN DE INGRESO. No confundir con ING-03 ni con ING-02, que son códigos de planilla.',
                            ],
                            [
                                'name' => 'hoja_recepcion',
                                'label' => 'Hoja de Recepción',
                                'type' => 'string',
                                'required' => true,
                                'ai_hint' => 'Número de la hoja de recepción del recuadro HOJA DE RECEPCIÓN: una R seguida de un número (R1, R2…).',
                            ],
                            [
                                'name' => 'dte',
                                'label' => 'N° de DTE',
                                'type' => 'string',
                                'required' => true,
                                'ai_hint' => 'Número del DTE impreso en el recuadro N° DE DTE, tal como figura (sin la fecha de emisión que va debajo).',
                            ],
                            [
                                'name' => 'renspa_origen',
                                'label' => 'RENSPA de origen',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'RENSPA impreso en el recuadro RENSPA, junto al proveedor y el establecimiento, tal como figura (ej: 01.01.0.00001/01). Vacío si no se lee.',
                            ],
                            [
                                'name' => 'hoja_numero',
                                'label' => 'Hoja N°',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Número de hoja del recuadro "Hoja N de M" (el N).',
                            ],
                            [
                                'name' => 'hoja_total',
                                'label' => 'De (total de hojas)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Total de hojas del recuadro "Hoja N de M" (el M).',
                            ],
                            [
                                'name' => 'fecha_recepcion',
                                'label' => 'Fecha de Recepción',
                                'type' => 'date',
                                'required' => false,
                                'ai_hint' => 'Fecha escrita a mano en el recuadro FECHA DE RECEPCIÓN (DD/MM/AAAA). Vacío si no se escribió. Si el recuadro dice LLEGARON EL, la fecha viene impresa: devolver vacío.',
                            ],
                            [
                                'name' => 'peso_promedio',
                                'label' => 'Peso promedio (kg)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Sólo en las hojas de peso promedio con una sola categoría: kg escritos a mano en el recuadro PESO PROMEDIO (KG) del encabezado. Vacío si la hoja no tiene ese recuadro o no se escribió.',
                            ],
                            [
                                'name' => 'peso_promedio_1',
                                'label' => 'Peso promedio categoría 1 (kg)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Sólo si la hoja tiene la banda PESO PROMEDIO POR CATEGORÍA: kg escritos a mano junto a la categoría número 1. Vacío si no existe o no se escribió.',
                            ],
                            [
                                'name' => 'peso_promedio_2',
                                'label' => 'Peso promedio categoría 2 (kg)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Sólo si la hoja tiene la banda PESO PROMEDIO POR CATEGORÍA: kg escritos a mano junto a la categoría número 2. Vacío si no existe o no se escribió.',
                            ],
                            [
                                'name' => 'peso_promedio_3',
                                'label' => 'Peso promedio categoría 3 (kg)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Sólo si la hoja tiene la banda PESO PROMEDIO POR CATEGORÍA: kg escritos a mano junto a la categoría número 3. Vacío si no existe o no se escribió.',
                            ],
                            [
                                'name' => 'peso_promedio_4',
                                'label' => 'Peso promedio categoría 4 (kg)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Sólo si la hoja tiene la banda PESO PROMEDIO POR CATEGORÍA: kg escritos a mano junto a la categoría número 4. Vacío si no existe o no se escribió.',
                            ],
                            [
                                'name' => 'cabezas_pagina',
                                'label' => 'Caravanas en esta página',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Número escrito a mano en el recuadro CARAVANAS EN ESTA PÁGINA, al pie de la grilla (sólo en las hojas que no son la última). Vacío si no existe o no se escribió.',
                            ],
                            [
                                'name' => 'cabezas_recibidas',
                                'label' => 'Total recibidas / identificadas',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Número escrito a mano en el recuadro TOTAL RECIBIDAS o IDENTIFICADAS, al pie de la grilla de la última hoja. Vacío si no existe o no se escribió.',
                            ],
                            [
                                'name' => 'muertos_viaje',
                                'label' => 'Muertos o caídos en viaje',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Número escrito a mano en el recuadro MUERTOS / CAÍDOS EN VIAJE, al pie de la grilla de la última hoja. Vacío si no existe o no se escribió.',
                            ],
                            [
                                'name' => 'observaciones',
                                'label' => 'Observaciones',
                                'type' => 'text',
                                'required' => false,
                                'ai_hint' => 'Texto escrito a mano en el recuadro OBSERVACIONES, al pie de la grilla. Vacío si no se escribió.',
                            ],
                        ],
                        'table_columns' => [
                            [
                                'name' => 'caravana',
                                'label' => 'Caravana',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Caravana escrita a mano en la columna CARAVANA de ESTE renglón: hasta 10 dígitos escritos sobre las marcas guía. Copiar los dígitos (y letras o guiones si los hay) exactamente, sin agregar ni quitar. Vacío si el renglón está en blanco.',
                            ],
                            [
                                'name' => 'cat',
                                'label' => 'Categoría',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Sólo si la hoja tiene columna CATEGORÍA o CAT.: lo escrito a mano en el renglón, COPIADO TAL CUAL: un número (1, 2…) o el nombre de la categoría (ej: Novillito, Torito). No corregir, no completar ni traducir un número a nombre. Vacío si la hoja no tiene esa columna o no se escribió.',
                            ],
                            [
                                'name' => 'sexo_m',
                                'label' => 'Sexo M',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Sólo si la hoja tiene el grupo SEXO (X): casilla M de ESTE renglón. UNA casilla por renglón. Devolver X si la casilla de ESTE renglón tiene una X o un tilde de tinta encima, y vacío si no. No deducirlo de otras columnas.',
                            ],
                            [
                                'name' => 'sexo_h',
                                'label' => 'Sexo H',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Sólo si la hoja tiene el grupo SEXO (X): casilla H de ESTE renglón. UNA casilla por renglón. Devolver X si la casilla de ESTE renglón tiene una X o un tilde de tinta encima, y vacío si no. No deducirlo de otras columnas.',
                            ],
                            [
                                'name' => 'raza',
                                'label' => 'Raza',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Sólo si la hoja tiene columna RAZA: lo escrito a mano en el renglón, COPIADO TAL CUAL: una letra (A, B…) o el nombre de la raza (ej: Braford, Brangus), aunque esté abreviado. No corregir ni completar. Vacío si la hoja no tiene esa columna o no se escribió.',
                            ],
                            [
                                'name' => 'pelaje',
                                'label' => 'Pelaje',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Sólo si la hoja tiene columna PELAJE: el pelaje escrito a mano en el renglón (ej: Colorado, Negro, Pampa), COPIADO TAL CUAL, aunque esté abreviado (Col., Ne). Vacío si la hoja no tiene esa columna o no se escribió.',
                            ],
                            [
                                'name' => 'lote',
                                'label' => 'Lote',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Sólo si la hoja tiene columna LOTE: el código escrito a mano en el renglón (L1, L2, L3… o T), COPIADO TAL CUAL, aunque sea sólo el número (1, 2). Vacío si la hoja no tiene esa columna o no se escribió.',
                            ],
                            [
                                'name' => 'ec',
                                'label' => 'Estado corporal (1 a 5)',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Estado corporal escrito a mano en la columna EST. CORP. del renglón: un número de 1 a 5, entero o con ,5 / .5 (ej: 3, 3,5, 2.5). Copiarlo tal como está escrito. Vacío si no se escribió.',
                            ],
                            [
                                'name' => 'peso',
                                'label' => 'Peso (kg)',
                                'type' => 'number',
                                'required' => false,
                                'ai_hint' => 'Peso en kg escrito a mano en la columna PESO del renglón. Vacío si no se escribió o si la hoja no tiene columna PESO (hoja de peso promedio).',
                            ],
                            [
                                'name' => 'lesion_ojo',
                                'label' => 'Lesión ojo',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Columna OJO, bajo LESIÓN AL ARRIBO (X): UNA casilla por renglón. Devolver X si la casilla de ESTE renglón tiene una X o un tilde de tinta encima, y vacío si no. No deducirlo de otras columnas.',
                            ],
                            [
                                'name' => 'lesion_oreja',
                                'label' => 'Lesión oreja',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Columna OREJA, bajo LESIÓN AL ARRIBO (X): UNA casilla por renglón. Devolver X si la casilla de ESTE renglón tiene una X o un tilde de tinta encima, y vacío si no. No deducirlo de otras columnas.',
                            ],
                            [
                                'name' => 'lesion_aplomo',
                                'label' => 'Lesión aplomo',
                                'type' => 'string',
                                'required' => false,
                                'ai_hint' => 'Columna APLOMO (renguera o golpe en las patas), bajo LESIÓN AL ARRIBO (X): UNA casilla por renglón. Devolver X si la casilla de ESTE renglón tiene una X o un tilde de tinta encima, y vacío si no. No deducirlo de otras columnas.',
                            ],
                        ],
                    ],
                ]
            );
        }
    }
}
