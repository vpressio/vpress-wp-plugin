<template>
  <div class="ma-3 color-scale">
    <p class="color-scale__hint">
      Cómo se asignan los colores a los valores del mapa de calor.
    </p>
    <!-- Radios, not a button row: the style column is too narrow for three. -->
    <v-radio-group
      v-model="type"
      density="compact"
      hide-details
      class="color-scale__types"
    >
      <v-radio
        v-for="option in options"
        :key="option.value"
        :value="option.value"
        :label="option.label"
        :data-scale="option.value"
      />
    </v-radio-group>
    <p class="color-scale__explain">
      {{ explanation }}
    </p>
    <v-text-field
      v-if="type === 'diverging'"
      v-model="midpoint"
      name="midpoint"
      type="number"
      label="Valor central"
      hint="Recibe el color del centro de la paleta: 0 para anomalías, 50 para un reparto."
      persistent-hint
      density="compact"
      variant="outlined"
      class="mt-2"
      @change="save"
    />
    <v-switch
      v-model="reverse"
      label="Invertir colores"
      density="compact"
      inset
      hide-details
      class="mt-1"
    />
  </div>
</template>
<script>
import { editorMixin } from '../mixins/index.js'

const OPTIONS = [
  { value: 'sequential', label: 'Continua', explain: 'Cada valor recibe su propio tono, del primer color al último.' },
  { value: 'diverging', label: 'Divergente', explain: 'Dos tonos que se alejan de un valor central: abajo y arriba de él. Funciona con una paleta divergente (Color de gráficas).' },
  { value: 'quantile', label: 'Por rangos', explain: 'Cinco grupos con el mismo número de celdas: el color indica el rango, no el valor.' }
]

export default {
  name: 'VpressConfigColorScale',
  mixins: [editorMixin],
  data() {
    return {
      options: OPTIONS,
      type: 'sequential',
      midpoint: 0,
      reverse: false
    }
  },
  computed: {
    explanation() {
      const option = OPTIONS.find((o) => o.value === this.type)
      return option ? option.explain : ''
    }
  },
  watch: {
    type() {
      this.save()
    },
    reverse() {
      this.save()
    }
  },
  created() {
    const saved = (this.editorStore.viz && this.editorStore.viz.getValues().colorScale) || {}
    this.type = OPTIONS.some((o) => o.value === saved.type) ? saved.type : 'sequential'
    this.midpoint = Number.isFinite(Number(saved.midpoint)) ? Number(saved.midpoint) : 0
    this.reverse = !!saved.reverse
  },
  methods: {
    save() {
      const midpoint = Number(this.midpoint)
      const value = {
        type: this.type,
        midpoint: Number.isFinite(midpoint) ? midpoint : 0,
        reverse: !!this.reverse
      }
      const current = this.editorStore.viz.getValues().colorScale || {}
      if (current.type === value.type && current.midpoint === value.midpoint && !!current.reverse === value.reverse) {
        return
      }
      return this.merge_value({ mutationType: 'colorScale', value })
    }
  }
}
</script>
<style scoped>
.color-scale__hint,
.color-scale__explain {
  font-size: 0.8rem;
  color: #555;
  margin: 0 0 8px;
}
.color-scale__explain {
  margin: 8px 0 0;
}
</style>
