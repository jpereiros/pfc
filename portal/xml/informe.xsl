<?xml version="1.0" encoding="UTF-8"?>
<!--
  Portal de Asistencias Centralizado (PAC)
  Transformación de los informes XML a HTML. El portal la aplica en el servidor
  (XSLTProcessor) y coloca el resultado dentro de su propia página: por eso se
  genera un fragmento <div> y no un documento HTML completo. Sin estilos en
  línea: la CSP del servidor solo admite la hoja de estilos externa.
-->
<xsl:stylesheet version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform">
  <xsl:output method="html" encoding="UTF-8" indent="yes"/>

  <!-- Fecha ISO (2026-12-14) a formato español (14/12/2026) -->
  <xsl:template name="fecha">
    <xsl:param name="f"/>
    <xsl:value-of select="concat(substring($f, 9, 2), '/', substring($f, 6, 2), '/', substring($f, 1, 4))"/>
  </xsl:template>

  <xsl:template name="pie">
    <p class="nota">
      Generado el <xsl:call-template name="fecha"><xsl:with-param name="f" select="@generado"/></xsl:call-template>
      a las <xsl:value-of select="substring(@generado, 12, 5)"/> por <xsl:value-of select="@generado_por"/>.
    </p>
  </xsl:template>

  <!-- Informe mensual ================================================== -->
  <xsl:template match="/informe_mensual">
    <div class="informe">
      <h2>Ausencias aprobadas · <xsl:value-of select="format-number(@mes, '00')"/>/<xsl:value-of select="@anio"/></h2>
      <xsl:choose>
        <xsl:when test="not(grupo)">
          <p>No hay ausencias aprobadas en este mes.</p>
        </xsl:when>
        <xsl:otherwise>
          <xsl:variable name="n" select="count(grupo/ausencia)"/>
          <xsl:variable name="d" select="sum(grupo/ausencia/dias)"/>
          <p>Total: <strong><xsl:value-of select="$n"/></strong>
             <xsl:choose><xsl:when test="$n = 1"> ausencia, </xsl:when><xsl:otherwise> ausencias, </xsl:otherwise></xsl:choose>
             <strong><xsl:value-of select="$d"/></strong>
             <xsl:choose><xsl:when test="$d = 1"> día.</xsl:when><xsl:otherwise> días.</xsl:otherwise></xsl:choose></p>
          <xsl:apply-templates select="grupo"/>
        </xsl:otherwise>
      </xsl:choose>
      <xsl:call-template name="pie"/>
    </div>
  </xsl:template>

  <xsl:template match="grupo">
    <h3>Grupo <xsl:value-of select="@nombre"/> (<xsl:value-of select="@ausencias"/>)</h3>
    <table>
      <thead><tr><th>Empleado</th><th>Tipo</th><th>Desde</th><th>Hasta</th><th>Días</th></tr></thead>
      <tbody>
        <xsl:for-each select="ausencia">
          <xsl:sort select="inicio"/>
          <tr>
            <td><xsl:value-of select="empleado"/><br/><small><xsl:value-of select="@uid"/></small></td>
            <td><xsl:value-of select="tipo"/></td>
            <td><xsl:call-template name="fecha"><xsl:with-param name="f" select="inicio"/></xsl:call-template></td>
            <td><xsl:call-template name="fecha"><xsl:with-param name="f" select="fin"/></xsl:call-template></td>
            <td><xsl:value-of select="dias"/></td>
          </tr>
        </xsl:for-each>
      </tbody>
    </table>
  </xsl:template>

  <!-- Informe por empleado ============================================= -->
  <xsl:template match="/informe_empleado">
    <div class="informe">
      <h2><xsl:value-of select="empleado/nombre"/> · <xsl:value-of select="@anio"/></h2>
      <p><xsl:value-of select="empleado/@uid"/> · <xsl:value-of select="empleado/email"/> ·
         grupo <xsl:value-of select="empleado/grupo"/></p>

      <h3>Saldo de vacaciones</h3>
      <xsl:choose>
        <xsl:when test="saldo">
          <table>
            <thead><tr><th>Asignados</th><th>Arrastrados</th><th>Festivos compensados</th>
                       <th>Solicitados</th><th>Disponibles</th></tr></thead>
            <tbody><tr>
              <td><xsl:value-of select="saldo/@asignados"/></td>
              <td><xsl:value-of select="saldo/@arrastrados"/></td>
              <td><xsl:value-of select="saldo/@compensados"/></td>
              <td><xsl:value-of select="saldo/@solicitados"/></td>
              <td><strong><xsl:value-of select="saldo/@disponibles"/></strong></td>
            </tr></tbody>
          </table>
        </xsl:when>
        <xsl:otherwise><p>Sin saldo asignado en este año.</p></xsl:otherwise>
      </xsl:choose>

      <h3>Solicitudes (<xsl:value-of select="count(solicitudes/solicitud)"/>)</h3>
      <xsl:if test="solicitudes/solicitud[@autoaprobada = 'true']">
        <p class="aviso">Solicitudes aprobadas por el propio solicitante:
           <strong><xsl:value-of select="count(solicitudes/solicitud[@autoaprobada = 'true'])"/></strong>.</p>
      </xsl:if>
      <table>
        <thead><tr><th>Tipo</th><th>Desde</th><th>Hasta</th><th>Días</th><th>Estado</th><th>Decisión</th></tr></thead>
        <tbody>
          <xsl:for-each select="solicitudes/solicitud">
            <xsl:sort select="inicio"/>
            <tr>
              <td><xsl:value-of select="tipo"/></td>
              <td><xsl:call-template name="fecha"><xsl:with-param name="f" select="inicio"/></xsl:call-template></td>
              <td><xsl:call-template name="fecha"><xsl:with-param name="f" select="fin"/></xsl:call-template></td>
              <td><xsl:value-of select="dias"/>
                <xsl:if test="dias_arrastre &gt; 0"><xsl:text> </xsl:text><small>(<xsl:value-of select="dias_arrastre"/> de arrastre)</small></xsl:if>
              </td>
              <td><span class="estado {@estado}"><xsl:value-of select="@estado"/></span></td>
              <td>
                <xsl:if test="decision">
                  <xsl:value-of select="decision/@gestor"/>,
                  <xsl:call-template name="fecha"><xsl:with-param name="f" select="decision/@fecha"/></xsl:call-template>
                  <xsl:if test="@autoaprobada = 'true'"><br/><small class="autoaprobada">autoaprobada</small></xsl:if>
                  <xsl:if test="string(decision)"><br/><small><xsl:value-of select="decision"/></small></xsl:if>
                </xsl:if>
              </td>
            </tr>
          </xsl:for-each>
        </tbody>
      </table>

      <h3>Festivos trabajados (<xsl:value-of select="count(festivos_trabajados/festivo)"/>)</h3>
      <xsl:if test="festivos_trabajados/festivo">
        <table>
          <thead><tr><th>Fecha</th><th>Festivo</th><th>Estado</th><th>Validado por</th></tr></thead>
          <tbody>
            <xsl:for-each select="festivos_trabajados/festivo">
              <tr>
                <td><xsl:call-template name="fecha"><xsl:with-param name="f" select="@fecha"/></xsl:call-template></td>
                <td><xsl:value-of select="."/></td>
                <td><span class="estado {@estado}"><xsl:value-of select="@estado"/></span></td>
                <td><xsl:value-of select="@validado_por"/></td>
              </tr>
            </xsl:for-each>
          </tbody>
        </table>
      </xsl:if>
      <xsl:call-template name="pie"/>
    </div>
  </xsl:template>
</xsl:stylesheet>
